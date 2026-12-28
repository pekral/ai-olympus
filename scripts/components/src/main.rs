//! Materialize the exact Agentic Vibes dependencies before the host reads them.
use std::{env, io, path::PathBuf, process::Command};

const TOOLS: &[(&str, &str)] = &[
    ("ai-code-graph", "32d58e25d2f852b215abcfc78c9fe6d5709ede8b"),
    ("ai-test-checks", "f6a49ebaf2479595ef59a51e257e3b7fd42e3c55"),
    (
        "ai-agent-memory",
        "1bed550232934c4b79078fdf9c803b690462d2b3",
    ),
    (
        "ai-agent-metrics",
        "f36a5e39d135f6ed04f93cd564e6534c26c0074e",
    ),
    (
        "ai-agent-router",
        "0995f9d551e912a1b003615d1c4b961952e1e230",
    ),
    (
        "ai-quality-gate",
        "5a8b862c346fea6186e1edf50476ba1a66b494ef",
    ),
    ("ai-team", "fa2d4ee6150a4d62a68f222664fb6f316f102c65"),
    (
        "ai-agent-policy",
        "45e7954eeb4cbff8190513bb062f5cf32e637e45",
    ),
    (
        "ai-review-engine",
        "1c93f74ce843ea95eff269e211b2f49bd06d81a1",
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
        if tools_only
            && !matches!(
                name,
                "ai-team"
                    | "ai-quality-gate"
                    | "ai-agent-router"
                    | "ai-agent-metrics"
                    | "ai-agent-memory"
                    | "ai-code-graph"
                    | "ai-agent-policy"
            )
        {
            continue;
        }
        let repository = match name {
            "ai-test-checks" => "ai-test-integrity",
            _ => name,
        };
        // Keep this source build separate from the release managed by ai-team.
        let install_root = if matches!(
            name,
            "ai-quality-gate"
                | "ai-agent-metrics"
                | "ai-agent-router"
                | "ai-agent-memory"
                | "ai-code-graph"
        ) {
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
