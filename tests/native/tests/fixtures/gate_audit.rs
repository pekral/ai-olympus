//! Offline stand-in for the gate's implicit Composer audit.
use std::{env, fs::OpenOptions, io::Write, path::Path, process::ExitCode};

fn main() -> ExitCode {
    assert_eq!(env::args().skip(1).collect::<Vec<_>>(), ["audit"]);
    let dir = Path::new(".claude/run");
    if dir.join("check-lock").exists() {
        assert!(env::var("AI_OLYMPUS_LOCK_HELD_BY").is_ok_and(|v| !v.is_empty()));
        for (resource, inherit, expected) in [
            ("test-services", true, 0),
            ("checkout", true, 3),
            ("test-services", false, 6),
        ] {
            let mut gate = std::process::Command::new(env::var_os("FIXTURE_GATE").unwrap());
            gate.env("AI_OLYMPUS_GATE_LOCK_TIMEOUT", "0");
            if !inherit {
                gate.env_remove("AI_OLYMPUS_LOCK_HELD_BY");
            }
            let output = gate
                .args([
                    "olympus-run",
                    "--exclusive",
                    "--resource",
                    resource,
                    "--command",
                    "make --version",
                ])
                .output()
                .unwrap();
            assert_eq!(
                output.status.code(),
                Some(expected),
                "{resource} inherit={inherit}: {output:?}"
            );
        }
    }
    OpenOptions::new()
        .create(true)
        .append(true)
        .open(dir.join("calls"))
        .unwrap()
        .write_all(b"a")
        .unwrap();
    ExitCode::from(u8::from(dir.join("fail").exists()))
}
