use super::*;
use aes_gcm::{
    Aes256Gcm, Nonce,
    aead::{Aead, KeyInit},
};
use keyring::Entry;
use serde::{Deserialize, Serialize};
use sha2::{Digest, Sha256};
use std::io::Write;
use zeroize::{Zeroize, Zeroizing};

const LOCKED: &str =
    "Nelze otevřít zabezpečené úložiště MCP. Zkontrolujte systémovou klíčenku a oprávnění.";
type Result<T> = std::result::Result<T, &'static str>;

#[derive(Serialize, Deserialize, Default)]
pub struct Server {
    pub name: String,
    pub enabled: bool,
    pub endpoint: String,
    pub args: Vec<String>,
    pub variable: String,
    pub secret: String,
}
impl Drop for Server {
    fn drop(&mut self) {
        self.secret.zeroize()
    }
}
impl Server {
    fn remote(&self) -> bool {
        self.endpoint.contains("://")
    }
    fn validate(&self) -> Result<()> {
        if self.name.is_empty()
            || self.name.eq_ignore_ascii_case("cockpit")
            || !self
                .name
                .bytes()
                .all(|c| c.is_ascii_alphanumeric() || c == b'_' || c == b'-')
        {
            return Err(
                "Název musí být jedinečný, bez mezer a diakritiky. Název cockpit je vyhrazený.",
            );
        }
        if self.endpoint.is_empty()
            || self.endpoint.contains(['\n', '\r', '\0', '$'])
            || self.args.iter().any(|a| a.contains(['\0', '$']))
            || self.secret.contains(['\n', '\r', '\0'])
        {
            return Err("Zkontrolujte adresu nebo příkaz, argumenty a token.");
        }
        if self.remote() {
            let u = url::Url::parse(&self.endpoint).map_err(|_| "Neplatná adresa MCP.")?;
            if !(u.scheme() == "https"
                || (u.scheme() == "http"
                    && matches!(u.host_str(), Some("localhost" | "127.0.0.1" | "[::1]"))))
                || !u.has_host()
                || !u.username().is_empty()
                || u.password().is_some()
                || u.query().is_some()
                || u.fragment().is_some()
                || !self.args.is_empty()
                || !self.variable.is_empty()
            {
                return Err(
                    "Použijte HTTPS bez přihlašovacích údajů, parametrů a argumentů. HTTP je povoleno jen místně.",
                );
            }
        } else if !self.secret.is_empty()
            && (!self
                .variable
                .bytes()
                .all(|c| c.is_ascii_uppercase() || c.is_ascii_digit() || c == b'_')
                || !["_TOKEN", "_KEY", "_SECRET", "_PASSWORD"]
                    .iter()
                    .any(|suffix| self.variable.ends_with(suffix)))
        {
            return Err("Pro místní token zadejte název proměnné, např. SERVICE_API_KEY.");
        }
        Ok(())
    }
}
fn validate(servers: &[Server]) -> Result<()> {
    for (i, s) in servers.iter().enumerate() {
        s.validate()?;
        if !s.secret.is_empty()
            && (s.endpoint.contains(&s.secret)
                || s.args.iter().any(|a| a.contains(&s.secret))
                || s.name.contains(&s.secret))
        {
            return Err("Token patří pouze do pole Token.");
        }
        if s.enabled
            && !s.secret.is_empty()
            && !s.remote()
            && (s.variable.starts_with("COCKPIT_")
                || servers[..i]
                    .iter()
                    .any(|v| v.enabled && v.variable == s.variable))
        {
            return Err("Použijte jedinečný název proměnné bez předpony COCKPIT_.");
        }
        if servers[..i]
            .iter()
            .any(|v| v.name.eq_ignore_ascii_case(&s.name))
        {
            return Err("Každý MCP server musí mít jiný název.");
        }
    }
    Ok(())
}

fn vault() -> Result<(PathBuf, String)> {
    let cwd = env::current_dir()
        .and_then(fs::canonicalize)
        .map_err(|_| LOCKED)?;
    let id = format!("{:x}", Sha256::digest(cwd.as_os_str().as_encoded_bytes()));
    let dir = env::home_dir()
        .ok_or(LOCKED)?
        .join(".ai-olympus")
        .join("cockpit-mcp");
    if dir.is_symlink() || dir.starts_with(cwd) {
        return Err(LOCKED);
    }
    Ok((dir.join(&id), id))
}
fn key(entry: &Entry, create: bool) -> Result<Zeroizing<Vec<u8>>> {
    match entry.get_secret() {
        Ok(bytes) => Ok(Zeroizing::new(bytes)),
        Err(keyring::Error::NoEntry) if create => {
            let mut bytes = Zeroizing::new(vec![0; 32]);
            getrandom::fill(&mut bytes).map_err(|_| LOCKED)?;
            entry.set_secret(&bytes).map_err(|_| LOCKED)?;
            Ok(bytes)
        }
        _ => Err(LOCKED),
    }
}
fn seal(key: &[u8], servers: &[Server]) -> Result<Vec<u8>> {
    let cipher = Aes256Gcm::new_from_slice(key).map_err(|_| LOCKED)?;
    let mut nonce = [0u8; 12];
    getrandom::fill(&mut nonce).map_err(|_| LOCKED)?;
    let plain = Zeroizing::new(serde_json::to_vec(servers).map_err(|_| LOCKED)?);
    let mut bytes = nonce.to_vec();
    bytes.extend(
        cipher
            .encrypt(&Nonce::from(nonce), plain.as_slice())
            .map_err(|_| LOCKED)?,
    );
    Ok(bytes)
}
fn open(key: &[u8], bytes: &[u8]) -> Result<Vec<Server>> {
    let (prefix, data) = bytes.split_at_checked(12).ok_or(LOCKED)?;
    let nonce: [u8; 12] = prefix.try_into().map_err(|_| LOCKED)?;
    let cipher = Aes256Gcm::new_from_slice(key).map_err(|_| LOCKED)?;
    let plain = Zeroizing::new(
        cipher
            .decrypt(&Nonce::from(nonce), data)
            .map_err(|_| LOCKED)?,
    );
    let servers: Vec<Server> = serde_json::from_slice(&plain).map_err(|_| LOCKED)?;
    validate(&servers)?;
    Ok(servers)
}
pub fn load() -> Result<Vec<Server>> {
    let (path, id) = vault()?;
    if !path.try_exists().map_err(|_| LOCKED)? {
        return Ok(vec![]);
    }
    let entry = Entry::new("cz.pekral.Cockpit.mcp", &id).map_err(|_| LOCKED)?;
    open(&key(&entry, false)?, &fs::read(path).map_err(|_| LOCKED)?)
}
pub fn save(servers: &[Server]) -> Result<()> {
    validate(servers)?;
    let (path, id) = vault()?;
    let dir = path.parent().ok_or(LOCKED)?;
    fs::create_dir_all(dir).map_err(|_| LOCKED)?;
    let lock = fs::OpenOptions::new()
        .create(true)
        .truncate(false)
        .write(true)
        .open(dir.join("write.lock"))
        .map_err(|_| LOCKED)?;
    lock.try_lock().map_err(|_| LOCKED)?;
    let exists = path.try_exists().map_err(|_| LOCKED)?;
    if !exists && servers.is_empty() {
        return Ok(());
    }
    let entry = Entry::new("cz.pekral.Cockpit.mcp", &id).map_err(|_| LOCKED)?;
    let bytes = seal(&key(&entry, !exists)?, servers)?;
    let mut tmp = tempfile::NamedTempFile::new_in(dir).map_err(|_| LOCKED)?;
    tmp.write_all(&bytes).map_err(|_| LOCKED)?;
    tmp.persist(path).map_err(|_| LOCKED)?;
    Ok(())
}

pub(super) fn configure(
    cmd: &mut tokio::process::Command,
    claude: bool,
    servers: &[Server],
    mut config: Value,
) {
    for (i, s) in servers.iter().enumerate().filter(|(_, s)| s.enabled) {
        let mut v = if s.remote() {
            json!({"url":s.endpoint})
        } else {
            json!({"command":s.endpoint,"args":s.args})
        };
        if claude {
            v["type"] = json!(if s.remote() { "http" } else { "stdio" });
        }
        if !s.secret.is_empty() {
            let var = format!("COCKPIT_MCP_{i}_TOKEN");
            cmd.env(&var, &s.secret);
            if s.remote() {
                if claude {
                    v["headers"] = json!({"Authorization":format!("Bearer ${{{var}}}")})
                } else {
                    v["bearer_token_env_var"] = json!(var)
                }
            } else if claude {
                v["env"] = json!({&s.variable:format!("${{{var}}}")})
            } else {
                // Codex only forwards variables under their original names.
                cmd.env_remove(var);
                cmd.env(&s.variable, &s.secret);
                v["env_vars"] = json!([s.variable]);
            }
        }
        config[&s.name] = v;
    }
    if claude {
        if config.as_object().is_some_and(|o| !o.is_empty()) {
            cmd.arg("--mcp-config")
                .arg(json!({"mcpServers":config}).to_string());
        }
    } else {
        for (name, fields) in config.as_object().unwrap() {
            for (field, value) in fields.as_object().unwrap() {
                cmd.arg("-c")
                    .arg(format!("mcp_servers.{name}.{field}={value}"));
            }
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn protected_config() {
        let mut s = Server::default();
        s.name = "example".into();
        s.endpoint = "https://example.test/mcp".into();
        s.enabled = true;
        s.secret = "fixture-only".into();
        let servers = [s];
        let mut bytes = seal(&[7; 32], &servers).unwrap();
        assert!(!String::from_utf8_lossy(&bytes).contains("fixture-only"));
        assert_eq!(open(&[7; 32], &bytes).unwrap()[0].secret, "fixture-only");
        bytes[15] ^= 1;
        assert!(open(&[7; 32], &bytes).is_err());
        for claude in [true, false] {
            let mut cmd = tokio::process::Command::new("fixture");
            configure(&mut cmd, claude, &servers, json!({}));
            let args = cmd
                .as_std()
                .get_args()
                .map(|v| v.to_string_lossy())
                .collect::<Vec<_>>()
                .join(" ");
            assert!(!args.contains("fixture-only") && args.contains("COCKPIT_MCP_0_TOKEN"));
        }
    }
    #[test]
    #[ignore = "requires an unlocked system credential store"]
    fn native_round_trip() {
        let entry = Entry::new(
            "cz.pekral.Cockpit.test",
            &format!("test-{}", getrandom::u64().unwrap()),
        )
        .unwrap();
        let first = key(&entry, true).unwrap();
        let second = key(&entry, false);
        entry.delete_credential().unwrap();
        assert!(first == second.unwrap());
    }
}
