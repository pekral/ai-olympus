//! Materialize the exact Agentic Vibes dependencies before the host reads them.
use std::{env, io, path::PathBuf, process::Command};

const TOOLS: &[(&str, &str)] = &[
    ("ai-test-checks", "51ab6ef9f0be5402ef346f67f469688097ec6a9c"),
    (
        "ai-agent-metrics",
        "f36a5e39d135f6ed04f93cd564e6534c26c0074e",
    ),
    (
        "ai-agent-router",
        "b3d6abc9e7fe8aeeeb270362a93d631ecc5a4846",
    ),
    ("ai-team", "8e616e5d4410f0837d2c1ba28179a50a22a660bb"),
    (
        "ai-agent-policy",
        "b5ef81940cd14a9c969748c1f29fb3226eb16117",
    ),
    (
        "ai-review-engine",
        "c9182db7dc6cab21c58f6dcbb727565fd31d34b8",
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
    let tools_only = env::args().nth(1).as_deref() == Some("--project-tools");
    let local = ["HOME", "USERPROFILE"]
        .iter()
        .filter_map(env::var_os)
        .find(|path| !path.is_empty())
        .map(PathBuf::from)
        .ok_or_else(|| io::Error::other("missing home"))?
        .join(".local");
    let offline = env::var("COMPOSER_DISABLE_NETWORK").is_ok_and(|s| s == "1");
    for &(name, revision) in TOOLS {
        if tools_only && !matches!(name, "ai-team" | "ai-agent-metrics") {
            continue;
        }
        let repository = match name {
            "ai-test-checks" => "ai-test-integrity",
            _ => name,
        };
        // Keep this source build separate from the release managed by ai-team.
        let install_root = if matches!(name, "ai-agent-metrics" | "ai-agent-router") {
            local.join("share/ai-olympus")
        } else {
            local.clone()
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
            .arg(&install_root)
            .arg(name);
        if offline {
            cargo.arg("--offline");
        }
        run(&mut cargo)?;
    }
    let team = local.join("bin/ai-team");
    if tools_only {
        let mut failed = false;
        for (name, mode) in [
            ("ai-instruction-checker", "--ensure"),
            ("context", "ensure"),
            ("skill-checker", "--ensure"),
        ] {
            if let Err(error) = run(Command::new(&team).args(["project-tools", name, mode])) {
                eprintln!("{name} unavailable: {error}");
                failed = true;
            }
        }
        if failed {
            return Err(io::Error::other("Some project tools were unavailable."));
        }
        return Ok(());
    }
    run(Command::new(team).arg("olympus").arg(&root))
}
