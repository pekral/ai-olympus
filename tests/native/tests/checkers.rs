//! Exercise the real installers against an isolated checkout and an invalid local download.
use std::{
    env, fs,
    os::unix::fs::symlink,
    path::{Path, PathBuf},
    process::Command,
};

struct Fixture {
    _temp: tempfile::TempDir,
    dir: PathBuf,
    tool: &'static str,
}
impl Fixture {
    fn new(tool: &'static str) -> Self {
        let temp = tempfile::tempdir().unwrap();
        let fixture = Self {
            dir: temp.path().canonicalize().unwrap(),
            _temp: temp,
            tool,
        };
        let dir = &fixture.dir;
        fs::create_dir(dir.join("bin")).unwrap();
        fs::create_dir(dir.join(".tools")).unwrap();
        fs::write(
            dir.join("mock.rs"),
            r#"
use std::{env,fs};
fn main(){
 let args=env::args_os().collect::<Vec<_>>();
 if let Some(i)=args.iter().position(|a|a=="-o"){
 fs::write(env::var_os("MARKER").unwrap(),[]).unwrap();
 fs::copy(env::current_exe().unwrap(),&args[i+1]).unwrap();
 }else{
 fs::write("executed",[]).unwrap();
 println!("skill-checker 0.1.0");
 }
}
"#,
        )
        .unwrap();
        assert!(
            Command::new("rustc")
                .current_dir(dir)
                .args(["mock.rs", "-o", "bin/curl"])
                .status()
                .unwrap()
                .success()
        );
        fixture
    }
    fn dest(&self) -> PathBuf {
        self.dir.join(".tools").join(self.tool)
    }
    fn git(&self, args: &[&str]) -> bool {
        Command::new("git")
            .current_dir(&self.dir)
            .args([
                "-c",
                "core.hooksPath=/dev/null",
                "-c",
                "core.excludesFile=/dev/null",
            ])
            .args(args)
            .status()
            .unwrap()
            .success()
    }
    fn ignored(&self, path: &str) -> bool {
        self.git(&["check-ignore", "-q", path])
    }
    fn reject(&self, option: &str, offline: bool, reason: &str, download: bool) {
        let marker = self.dir.join("downloaded");
        let path = env::join_paths(
            std::iter::once(self.dir.join("bin"))
                .chain(env::split_paths(&env::var_os("PATH").unwrap())),
        )
        .unwrap();
        let out = Command::new(env::home_dir().unwrap().join(".local/bin/ai-team"))
            .current_dir(&self.dir)
            .args(["project-tools", self.tool, option])
            .env("PATH", path)
            .env("MARKER", &marker)
            .env("GIT_CONFIG_GLOBAL", "/dev/null")
            .env("COMPOSER_DISABLE_NETWORK", if offline { "1" } else { "0" })
            .output()
            .unwrap();
        assert!(!out.status.success(), "{out:?}");
        assert!(
            String::from_utf8_lossy(&out.stderr).contains(reason),
            "{out:?}"
        );
        assert!(!self.dir.join("executed").exists());
        assert_eq!(marker.exists(), download, "{out:?}");
        if download {
            fs::remove_file(marker).unwrap();
        }
    }
}
fn unchanged(path: &Path) {
    assert_eq!(fs::read(path).unwrap(), b"private");
}

#[test]
fn skill_checker_protects_collisions_tracked_files_and_links() {
    let f = Fixture::new("skill-checker");
    assert!(f.git(&["init", "-q"]));
    let dest = f.dest();
    fs::write(&dest, "private").unwrap();
    f.reject("--ensure", false, "Ignore ./.tools/skill-checker", false);
    unchanged(&dest);
    assert!(!f.ignored(".tools/skill-checker"));
    fs::remove_file(&dest).unwrap();
    f.reject("--ensure", false, "Archive SHA-256 mismatch.", true);
    assert!(f.ignored(".tools/skill-checker"));
    fs::write(f.dir.join(".tools/.gitignore"),"/ai-code-graph\n/ai-code-graph.exe\n/ai-context-packer\n/ai-context-packer.exe\n/.install-*/\n/.olympus-context-tools\n/ai-instruction-checker\n/ai-instruction-checker.exe\n/.olympus-instruction-checker\n").unwrap();
    f.reject("--ensure", false, "Archive SHA-256 mismatch.", true);
    assert!(!dest.exists());
    assert!(f.ignored(".tools/skill-checker") && f.ignored(".tools/skill-checker.exe"));
    let original = f.dir.join("bin/curl");
    fs::copy(&original, &dest).unwrap();
    f.reject("--ensure", false, "Archive SHA-256 mismatch.", true);
    f.reject("--ensure", true, "Composer disabled network access.", false);
    assert!(f.git(&["add", "-f", ".tools/skill-checker"]));
    f.reject(
        "--ensure",
        false,
        "Ignore ./.tools/skill-checker before installation.",
        false,
    );
    assert!(fs::read(&dest).unwrap() == fs::read(&original).unwrap());
    fs::remove_file(&dest).unwrap();
    symlink("../bin/curl", &dest).unwrap();
    f.reject("--ensure", false, "Refusing a symbolic link", false);
    assert!(dest.is_symlink());
}

#[test]
fn instruction_checker_preserves_previous_binary_even_on_replacement() {
    let f = Fixture::new("ai-instruction-checker");
    let dest = f.dest();
    fs::write(&dest, "private").unwrap();
    f.reject("--replace", false, "Binary SHA-256 mismatch.", true);
    unchanged(&dest);
    f.reject("--ensure", false, "Refusing to overwrite", false);
    unchanged(&dest);
    fs::remove_file(&dest).unwrap();
    f.reject("--ensure", true, "Composer disabled network access", false);
    fs::write(f.dir.join("original"), "private").unwrap();
    symlink("../original", &dest).unwrap();
    f.reject("--replace", false, "Refusing a symbolic link", false);
    assert!(dest.is_symlink());
    unchanged(&dest);
    fs::rename(f.dir.join(".tools"), f.dir.join("previous-tools")).unwrap();
    symlink("previous-tools", f.dir.join(".tools")).unwrap();
    fs::remove_file(&dest).unwrap();
    fs::write(&dest, "private").unwrap();
    f.reject("--replace", false, "Refusing a symbolic link", false);
    unchanged(&dest);
}

#[test]
fn instruction_checker_retries_only_after_private_files_move() {
    let f = Fixture::new("ai-instruction-checker");
    assert!(f.git(&["init", "-q"]));
    let graph = f.dir.join(".tools/ai-code-graph");
    fs::write(&graph, "private").unwrap();
    fs::write(f.dest(), "private").unwrap();
    for _ in 0..2 {
        f.reject(
            "--ensure",
            false,
            "Ignore ./.tools/ai-instruction-checker before installation.",
            false,
        );
        assert!(!f.ignored(".tools/ai-code-graph"));
        unchanged(&graph);
        unchanged(&f.dest());
    }
    fs::remove_file(graph).unwrap();
    f.reject(
        "--ensure",
        false,
        "Ignore ./.tools/ai-instruction-checker before installation.",
        false,
    );
    assert!(f.ignored(".tools/ai-code-graph"));
    fs::remove_file(f.dest()).unwrap();
    f.reject("--ensure", false, "Binary SHA-256 mismatch.", true);
    assert!(f.ignored(".tools/ai-instruction-checker"));
}
