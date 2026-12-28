//! Materialize the exact Agentic Vibes dependencies before the host reads them.
use std::{env, io, path::PathBuf, process::Command};

const TOOLS: &[(&str, &str)] = &[
    ("ai-code-graph", "32d58e25d2f852b215abcfc78c9fe6d5709ede8b"),
    ("ai-test-checks", "5e0ddc75f20363bda4286411371b1182393fbd0e"),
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
        "6ea106f45f17bc0b30188b40a3e69dba3f147770",
    ),
    ("ai-team", "1d1059d997368b1afc438928339be7831f6f3285"),
    (
        "ai-agent-policy",
        "663e7eb4285389a76af51ae38a023d45f45f0afd",
    ),
    (
        "ai-review-engine",
        "242635a2a7f4933b94737ec87b1ff63a35a27887",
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
