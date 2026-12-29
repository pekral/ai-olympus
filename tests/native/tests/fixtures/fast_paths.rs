use std::{env, fs};
fn main() {
    assert_eq!(
        env::args().skip(1).collect::<Vec<_>>(),
        ["lint", "./-a.rs", "space name.rs"]
    );
    assert!(env::var("AI_OLYMPUS_LOCK_HELD_BY").is_ok_and(|chain| !chain.is_empty()));
    fs::create_dir_all(".claude/run").unwrap();
    fs::write(".claude/run/selected", "matched").unwrap();
}
