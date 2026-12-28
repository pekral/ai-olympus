//! Materialize the exact Agentic Vibes dependencies before the host reads them.
use std::{env, io, path::PathBuf, process::Command};

const TOOLS: &[(&str, &str)] = &[
    ("ai-code-graph", "32d58e25d2f852b215abcfc78c9fe6d5709ede8b"),
    ("ai-test-checks", "51ab6ef9f0be5402ef346f67f469688097ec6a9c"),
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
        "c072375ed66ab0894ab9a78d626dec43a0d3e79e",
    ),
    ("ai-team", "880c064dc7c1339092f8786ce8ca9f3855fe1bfe"),
    (
        "ai-agent-policy",
        "45e7954eeb4cbff8190513bb062f5cf32e637e45",
    ),
    (
        "ai-review-engine",
        "7b7d115ab328ad726e465effae4f06c80e1b192a",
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
            "ai-agent-metrics" | "ai-agent-router" | "ai-agent-memory" | "ai-code-graph"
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
