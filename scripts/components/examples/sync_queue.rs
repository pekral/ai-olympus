//! Optional consumer fixture for the local Composer network audit.
use std::process::Command;

fn main() {
    let binary = std::env::home_dir()
        .unwrap()
        .join(".local/bin/ai-test-checks");
    let run = Command::new(binary)
        .current_dir(concat!(env!("CARGO_MANIFEST_DIR"), "/../.."))
        .args([
            "network-proxy",
            "--test",
            "tests/Feature/ProfileSyncTest.php",
            "--previous",
            "tests/Feature/AccountTest.php",
            "--",
            "php",
            "tests/Fixtures/test-audit-network/sync-queue-outbound.php",
        ])
        .output()
        .expect("run the installed network proxy");
    assert_eq!(run.status.code(), Some(4), "{run:?}");
    let line = String::from_utf8(run.stdout).unwrap();
    assert!(line.contains("test=tests/Feature/ProfileSyncTest.php host=crm.invalid previous=tests/Feature/AccountTest.php"));
    assert!(run.stderr.is_empty(), "{:?}", run.stderr);
}
