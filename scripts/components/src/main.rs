//! Materialize the exact Agentic Vibes dependencies before the host reads them.
use std::{env, io, path::PathBuf, process::Command};

const TOOLS: &[(&str, &str)] = &[
    ("ai-code-graph", "51c5299254586d62c5377828d56bbfb07868cc14"),
    ("ai-test-checks", "24fd9ff44728296c875e8643ddaaaf479429afe0"),
    (
        "ai-agent-memory",
        "1bed550232934c4b79078fdf9c803b690462d2b3",
    ),
    (
        "ai-agent-metrics",
        "dab4040b3e7914da730f7bac41a949dc9c6957ef",
    ),
    (
        "ai-agent-router",
        "0995f9d551e912a1b003615d1c4b961952e1e230",
    ),
    (
        "ai-quality-gate",
        "45c34e68d305ccbf9d99d14aa3e8cced48cec88c",
    ),
    ("ai-team", "bc79aeba7058c9078d90faa856f7226197bb8d7a"),
    (
        "ai-agent-policy",
        "b7fa679f12ac4f1ecfd9abe2749880c2aacd6a86",
    ),
    (
        "ai-review-engine",
        "e76aba0e63a2a003ea3f36da91e3a0ea8ddbb86d",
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
        return run(Command::new(team).args(["project-tools", "ensure"]));
    }
    run(Command::new(team).arg("olympus").arg(&root))
}
