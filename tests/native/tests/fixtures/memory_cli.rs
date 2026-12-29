//! Adapter for the single-executable memory-read interface, using the real Rust installer.
use std::{env, os::unix::process::CommandExt, process::Command};

fn main() {
    let args: Vec<_> = env::args_os().skip(1).collect();
    assert_eq!(args[0], "memory");
    let error = Command::new(env::var_os("FIXTURE_TEAM").unwrap())
        .arg("olympus-cli")
        .arg(env::var_os("FIXTURE_PACKAGE").unwrap())
        .args(args)
        .exec();
    panic!("{error}");
}
