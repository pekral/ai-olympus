use super::*;
use zeroize::Zeroizing;

// Filter only the displayed copy. Provider IDs, approval payloads and tool arguments
// must survive the round trip unchanged.
#[derive(Default)]
pub(super) struct Redaction {
    patterns: Zeroizing<Vec<String>>,
}
impl Redaction {
    pub fn new(servers: &[mcp::Server]) -> Self {
        let mut filter = Self::default();
        for server in servers.iter().filter(|s| s.enabled && !s.secret.is_empty()) {
            let encoded = json!(server.secret).to_string();
            let escaped = &encoded[1..encoded.len() - 1];
            if escaped != server.secret {
                filter.patterns.push(escaped.to_string())
            }
            filter.patterns.push(server.secret.clone());
        }
        filter.patterns.sort_by_key(|s| std::cmp::Reverse(s.len()));
        filter
    }
    pub fn mask(&self, value: &mut String) {
        for secret in self.patterns.iter() {
            if value.contains(secret) {
                *value = value.replace(secret, "[skryto]")
            }
        }
    }
    pub fn event(&self, event: &mut Value) {
        if self.patterns.is_empty() {
            return;
        }
        for key in ["text", "name"] {
            if let Some(Value::String(s)) = event.get_mut(key) {
                self.mask(s)
            }
        }
        if let Some(Value::Array(names)) = event.get_mut("names") {
            for name in names {
                if let Value::String(s) = name {
                    self.mask(s)
                }
            }
        }
    }
    // Hold the longest suffix that could be the start of a credential.
    pub fn chunk(&self, pending: &mut String, text: &mut String) {
        if self.patterns.is_empty() {
            return;
        }
        if !pending.is_empty() {
            text.insert_str(0, pending);
            pending.clear()
        }
        self.mask(text);
        let max = self.patterns[0].len();
        let start = text.floor_char_boundary(text.len().saturating_sub(max));
        if let Some((i, _)) = text[start..].char_indices().find(|(i, _)| {
            self.patterns
                .iter()
                .any(|secret| secret.starts_with(&text[start + i..]))
        }) {
            *pending = text.split_off(start + i)
        }
    }
}
#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn escaped_and_split_values_never_modify_protocol_fields() {
        let mut server = mcp::Server::default();
        server.enabled = true;
        server.secret = "a\\b\"c".into();
        let filter = Redaction::new(&[server]);
        let raw = r#"{"type":"prompt","text":"a\\b\"c","id":"a\\b\"c"}"#;
        let mut event: Value = serde_json::from_str(raw).unwrap();
        filter.event(&mut event);
        assert_eq!(event["text"], "[skryto]");
        assert_eq!(event["id"], "a\\b\"c");
        let mut error = raw.to_owned();
        filter.mask(&mut error);
        assert!(!error.contains("a\\\\b"));
        let mut pending = String::new();
        let mut first = "ok a\\".to_string();
        filter.chunk(&mut pending, &mut first);
        assert_eq!(first, "ok ");
        let mut rest = "b\"c!".to_owned();
        filter.chunk(&mut pending, &mut rest);
        assert_eq!(rest, "[skryto]!");
    }
}
