//! Exercise the installed scanner with a synchronous job and a serial event stream.
use std::{
    env, fs,
    io::{Read, Write},
    net::TcpStream,
    process::Command,
    time::Duration,
};

fn sync_customer() {
    let proxy = env::var("AI_OLYMPUS_NETWORK_PROXY").unwrap();
    let address = proxy.strip_prefix("http://127.0.0.1:").unwrap();
    let mut client = TcpStream::connect(("127.0.0.1", address.parse::<u16>().unwrap())).unwrap();
    client
        .set_read_timeout(Some(Duration::from_secs(5)))
        .unwrap();
    client
        .write_all(b"CONNECT crm.invalid:443 HTTP/1.1\r\nHost: crm.invalid\r\n\r\n")
        .unwrap();
    let mut status = [0; 12];
    client.read_exact(&mut status).unwrap();
    assert_eq!(&status, b"HTTP/1.1 502");
}

fn main() {
    let args = env::args_os().skip(1).collect::<Vec<_>>();
    if args.first().is_some_and(|s| s == "fixture") {
        if args.len() > 1 {
            assert_eq!(args[1], "--log-events-text");
            assert_eq!(args[3], "--log-junit");
            fs::write(&args[2], "Test Preparation Started (AccountTest::login)\nTest Finished (AccountTest::login)\nTest Preparation Started (ProfileSyncTest::sync)\n").unwrap();
            sync_customer();
            fs::write(&args[4], r#"<testsuite><testcase class="AccountTest" file="tests/Feature/AccountTest.php"/><testcase class="ProfileSyncTest" file="tests/Feature/ProfileSyncTest.php"/></testsuite>"#).unwrap();
        } else {
            sync_customer();
        }
        return;
    }
    let binary = env::home_dir().unwrap().join(".local/bin/ai-test-checks");
    for options in [
        &[
            "--test",
            "tests/Feature/ProfileSyncTest.php",
            "--previous",
            "tests/Feature/AccountTest.php",
        ][..],
        &["--phpunit"][..],
    ] {
        let run = Command::new(&binary)
            .arg("network-proxy")
            .args(options)
            .arg("--")
            .arg(env::current_exe().unwrap())
            .arg("fixture")
            .output()
            .expect("run the installed network proxy");
        assert_eq!(run.status.code(), Some(4), "{run:?}");
        let line = String::from_utf8(run.stdout).unwrap();
        assert_eq!(
            line.trim(),
            "external connection test=tests/Feature/ProfileSyncTest.php host=crm.invalid previous=tests/Feature/AccountTest.php"
        );
        assert!(run.stderr.is_empty(), "{:?}", run.stderr);
    }
}
