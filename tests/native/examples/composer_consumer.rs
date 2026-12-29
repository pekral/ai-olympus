//! Assemble the local Composer consumer used by the installer matrix.
use serde_json::{Value, json};
use std::{env, fs, path::PathBuf};

fn main() -> Result<(), Box<dyn std::error::Error>> {
    let dir = PathBuf::from(env::var("RUNNER_TEMP")?);
    let archive = dir.join("ai-olympus-dist/ai-olympus.zip");
    if !archive.is_absolute() || !archive.is_file() {
        return Err("expected the local Olympus distribution archive".into());
    }
    let mut package: Value = serde_json::from_slice(&fs::read("composer.json")?)?;
    if package["name"] != "pekral/ai-olympus" || package.get("bin").is_some() {
        return Err("expected the Olympus Composer plugin without published binaries".into());
    }
    package["version"] = json!("0.1");
    package["dist"] = json!({"type":"zip","url":format!("file://{}",archive.display())});
    let consumer = json!({
        "name":"ai-olympus/compatibility-test",
        "require":{"pekral/ai-olympus":"0.1"},
        "repositories":[{"type":"package","package":package},{"packagist.org":false}],
        "config":{"allow-plugins":{"pekral/ai-olympus":true}}
    });
    fs::write(
        dir.join("ai-olympus-consumer/composer.json"),
        serde_json::to_vec_pretty(&consumer)?,
    )?;
    Ok(())
}
