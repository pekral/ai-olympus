use std::{collections::BTreeSet, fs, path::Path};

fn read(name: &str) -> String {
    let root = Path::new(env!("CARGO_MANIFEST_DIR"))
        .ancestors()
        .nth(2)
        .unwrap();
    fs::read_to_string(root.join(name)).unwrap()
}

fn keys(text: &str) -> BTreeSet<&str> {
    text.split_once("\n## Project manifest\n")
        .unwrap()
        .1
        .lines()
        .take_while(|line| !line.starts_with("## "))
        .filter_map(|line| {
            line.strip_prefix("| `")?
                .split_once("` |")
                .map(|pair| pair.0)
        })
        .collect()
}

#[test]
fn restored_manifest_matches_the_installation_guide() {
    let guide = read("docs/installation.md");
    let rules = read("rules/general/general.md");
    let expected = keys(&rules);
    assert!(!expected.is_empty());
    let mut documented = keys(&guide);
    documented.remove("coverage.ci-check");
    assert_eq!(documented, expected);
    let readme = read("README.md");
    assert!(readme.contains("(docs/installation.md#project-manifest)"));
    assert!(readme.contains("(docs/installation.md#cli-switches)"));
    assert!(guide.contains("\n## CLI Switches\n"));
}

#[test]
fn installation_explains_how_to_repair_the_default_branch() {
    let guide = read("docs/installation.md");
    assert!(guide.contains("The default branch is the branch `refs/remotes/origin/HEAD` names, and never a guessed `main` or `master`."));
    assert!(guide.contains("run `git remote set-head origin --auto` once in the project."));
}

#[test]
fn install_examples_select_the_development_branch() {
    let security = read("SECURITY.md");
    assert!(security.contains(
        "When you `composer require pekral/ai-olympus:dev-master --dev`, Composer may ask:"
    ));
    assert!(security.contains("composer require pekral/ai-olympus:dev-master --dev --no-plugins   # skip the plugin during install"));
    assert!(!security.contains("composer require pekral/ai-olympus`,"));
    assert!(!security.contains("composer require pekral/ai-olympus --dev --no-plugins"));
    let article = read("docs/marketing/launch-article.en.md");
    assert!(article.contains("composer require pekral/ai-olympus:dev-master --dev"));
    assert!(!article.contains("composer require pekral/ai-olympus --dev"));
}

#[test]
fn restored_audit_rule_describes_when_label_writes_are_linked() {
    let rule = read("rules/compound-engineering/orchestration.md");
    assert!(rule.contains("prints a `linked:` line for each issue that an earlier creation line names and that has at least one later label write"));
    assert!(rule.contains("or a wrapper line (`ai-team file-deferred-moderate`) whose target is the issue URL and whose result says `created`"));
}
