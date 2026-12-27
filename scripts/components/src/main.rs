//! Materialize the exact Agentic Vibes dependencies before the host reads them.
use std::{env, io, path::PathBuf, process::Command};

const TOOLS: &[(&str, &str)] = &[
    ("ai-test-checks", "5180795a3a29ebc436f73cd7e3c51ac54735584e"),
    ("ai-team", "492a1fe831128ab164c7eff3bc8f0e9a827c865b"),
    (
        "ai-agent-policy",
        "d18579189b05cdf1af524ab94534c53dcb8e3870",
    ),
    (
        "ai-review-engine",
        "d486260a9219d77d789ded3b6ff7046028b99ef9",
    ),
];

fn run(command: &mut Command) -> io::Result<()> {
    let status = command.status()?;
    if !status.success() {
        return Err(io::Error::other(format!(
            "{command:?} exited with {status}"
        )));
    }
    Ok(())
}

fn main() -> io::Result<()> {
    let root = PathBuf::from(env!("CARGO_MANIFEST_DIR"))
        .join("../..")
        .canonicalize()?;
    let local = env::home_dir()
        .ok_or_else(|| io::Error::other("missing home"))?
        .join(".local");
    let offline = env::var("COMPOSER_DISABLE_NETWORK").is_ok_and(|s| s == "1");
    for &(name, revision) in TOOLS {
        let repository = match name {
            "ai-test-checks" => "ai-test-integrity",
            _ => name,
        };
        let mut cargo = Command::new(env!("CARGO"));
        cargo
            .current_dir(&root)
            .args([
                "install",
                "--locked",
                "--git",
                &format!("https://github.com/agentic-vibes/{repository}"),
                "--rev",
                revision,
                "--root",
            ])
            .arg(&local)
            .arg(name);
        if offline {
            cargo.arg("--offline");
        }
        run(&mut cargo)?;
    }
    run(Command::new(local.join("bin/ai-team"))
        .arg("olympus")
        .arg(&root))
}
