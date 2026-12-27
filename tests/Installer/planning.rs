//! Exercise the installed policy and router together from an isolated Git checkout.
use std::{
    fs,
    io::Write,
    path::PathBuf,
    process::{Command, Stdio},
};

struct Project(PathBuf);
impl Drop for Project {
    fn drop(&mut self) {
        fs::remove_dir_all(&self.0).unwrap();
    }
}

impl Project {
    fn git(&self, args: &[&str]) {
        let output = Command::new("git")
            .current_dir(&self.0)
            .args([
                "-c",
                "user.name=Fixture",
                "-c",
                "user.email=test@example.invalid",
                "-c",
                "core.hooksPath=/dev/null",
            ])
            .args(args)
            .output()
            .unwrap();
        assert!(output.status.success(), "{:?}", output.stderr);
    }
    fn plan(&self, args: &[&str], input: &str, code: i32) -> String {
        let mut child = Command::new(
            std::env::home_dir()
                .unwrap()
                .join(".local/share/ai-olympus/bin/ai-agent-router"),
        )
        .current_dir(&self.0)
        .arg("parallel")
        .args(args)
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .spawn()
        .unwrap();
        child
            .stdin
            .take()
            .unwrap()
            .write_all(input.as_bytes())
            .unwrap();
        let result = child.wait_with_output().unwrap();
        assert_eq!(result.status.code(), Some(code));
        String::from_utf8(result.stdout).unwrap()
    }
}

#[test]
fn the_default_branch_controls_parallelism() {
    let root = std::env::temp_dir().join(format!("olympus-planning-{}", std::process::id()));
    fs::create_dir(&root).unwrap();
    let p = Project(root);
    p.git(&["init", "-q"]);
    let manifest = p.0.join("composer.json");
    let units = "a|FAST||a\nb|STANDARD||b\nc|FAST||c\n";
    for limit in [1, 3] {
        let config = r#"{"extra":{"ai-olympus":{"parallel":{"max-units":LIMIT}}}}"#;
        fs::write(&manifest, config.replace("LIMIT", &limit.to_string())).unwrap();
        p.git(&["add", "composer.json"]);
        p.git(&["commit", "-qm", "fixture"]);
        p.git(&["update-ref", "refs/remotes/origin/stable", "HEAD"]);
        p.git(&[
            "symbolic-ref",
            "refs/remotes/origin/HEAD",
            "refs/remotes/origin/stable",
        ]);
        fs::write(&manifest, config.replace("LIMIT", "2")).unwrap();
        let plan = p.plan(&[], units, 0);
        assert!(plan.starts_with(&format!("max_concurrent={limit}\n")));
        assert!(plan.contains(if limit == 1 {
            "batches=3\n"
        } else {
            "batch.1=a,b,c\n"
        }));
    }
    let conflict = p.plan(&[], "a|FAST||dir\nb|STANDARD||dir/b", 0);
    assert!(conflict.contains("reason.b=files-overlap:a:dir/b\n"));
    assert!(p.plan(&[], "a|FAST|b|a\nb|FAST||b", 1).is_empty());
    assert_eq!(
        p.plan(
            &["--step"],
            "step|a|heavy|tree-a|||\nlive|b|heavy|tree-b||",
            0
        ),
        "step=a\ndecision=wait\nlock=gate\nblocker=b\nreason=heavy-job:b\n"
    );
}

#[test]
fn preparation_reads_configured_labels_only_from_the_default_branch() {
    let root = std::env::temp_dir().join(format!("olympus-labels-{}", std::process::id()));
    fs::create_dir(&root).unwrap();
    let p = Project(root);
    p.git(&["init", "-q"]);
    let manifest = p.0.join("composer.json");
    let config = r#"{"extra":{"ai-olympus":{"bug":{"labels":["defect report"]}}}}"#;
    fs::write(&manifest, config).unwrap();
    p.git(&["add", "composer.json"]);
    p.git(&["commit", "-qm", "fixture"]);
    p.git(&["update-ref", "refs/remotes/origin/stable", "HEAD"]);
    p.git(&[
        "symbolic-ref",
        "refs/remotes/origin/HEAD",
        "refs/remotes/origin/stable",
    ]);
    fs::write(&manifest, config.replace("defect report", "changed")).unwrap();
    for (labels, expected) in [
        ("Defect Report", "bug"),
        ("changed", "standard"),
        ("bug", "standard"),
    ] {
        fs::write(
            p.0.join("issue.json"),
            r#"{"kind":"issue","labels":["LABEL"],"issueTypeComplete":true}"#
                .replace("LABEL", labels),
        )
        .unwrap();
        let result = Command::new(std::env::home_dir().unwrap().join(".local/bin/ai-team"))
            .current_dir(&p.0)
            .args(["prepare-source", "github", "issue.json"])
            .output()
            .unwrap();
        assert!(
            result.status.success(),
            "{}",
            String::from_utf8_lossy(&result.stderr)
        );
        assert!(
            String::from_utf8(result.stdout)
                .unwrap()
                .contains(&format!(r#""path":"{expected}""#))
        );
    }
}
