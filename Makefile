.PHONY: help rust-fmt rust-check install test test-all test-integration clean setup-and-test instruction-check

help:
	@echo "make install, rust-fmt, rust-check, test, test-integration, instruction-check or clean"

rust-fmt:
	cargo fmt --manifest-path scripts/components/Cargo.toml
	cargo fmt --manifest-path tests/native/Cargo.toml

rust-check:
	cargo fmt --manifest-path scripts/components/Cargo.toml --check
	cargo fmt --manifest-path tests/native/Cargo.toml --check
	cargo clippy --locked --manifest-path scripts/components/Cargo.toml --all-targets -- -D warnings
	cargo clippy --locked --manifest-path tests/native/Cargo.toml --all-targets -- -D warnings
	cargo test --locked --manifest-path scripts/components/Cargo.toml

# Install dependencies
install:
	composer install

test test-all: rust-check test-integration

test-integration:
	cargo test --locked --manifest-path tests/native/Cargo.toml
	@set -eu; tmp=$$(mktemp -d); trap 'rm -f "$$tmp/planning"; rmdir "$$tmp"' EXIT; \
		rustc --edition 2024 --test tests/Installer/planning.rs -o "$$tmp/planning"; \
		"$$tmp/planning"

clean:
	cargo clean --manifest-path scripts/components/Cargo.toml
	cargo clean --manifest-path tests/native/Cargo.toml

setup-and-test: install test

instruction-check:
	composer instruction-check
