//! Materialize the exact Agentic Vibes dependencies before the host reads them.
use std::{env, io, path::PathBuf, process::Command};

const TOOLS: &[(&str, &str)] = &[
    ("ai-code-graph", "51c5299254586d62c5377828d56bbfb07868cc14"),
    ("ai-test-checks", "24fd9ff44728296c875e8643ddaaaf479429afe0"),
    (
        "ai-agent-memory",
        "f2a55da02a1108bab2003e4bc81d77821bfa0bcf",
    ),
    (
        "ai-agent-metrics",
        "ab9287cfb99eb414b8441a97902873b5883b3341",
    ),
    (
        "ai-agent-router",
        "0995f9d551e912a1b003615d1c4b961952e1e230",
    ),
    (
        "ai-quality-gate",
        "45c34e68d305ccbf9d99d14aa3e8cced48cec88c",
    ),
    ("ai-team", "4a478dc6caa07b36ade6f82afe5a1be58919e745"),
    (
        "ai-agent-policy",
        "b7fa679f12ac4f1ecfd9abe2749880c2aacd6a86",
    ),
    (
        "ai-review-engine",
        "3468ab182b999eeff4cae77ca4f23ee5a8244d81",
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
