#!/bin/sh
# Exercise Composer's upgrade path without allowing a download or execution.
set -eu
installer="$HOME/.local/bin/ai-team"
sandbox=$(mktemp -d)
trap 'rm -rf "$sandbox"' EXIT
cd "$sandbox"
git init -q
mkdir bin .tools
export PATH="$sandbox/bin:$PATH" MARKER="$sandbox/downloaded"
cat >bin/curl <<'SH'
#!/bin/sh
set -eu
while [ "$1" != -o ]; do shift; done
touch "$MARKER"
echo invalid >"$2"
SH
chmod +x bin/curl

# Retry after a collision without ever hiding the private file.
(
    mkdir collision
    cd collision
    git init -q
    mkdir .tools
    echo private >.tools/skill-checker
    if "$installer" project-tools skill-checker --ensure >log 2>&1; then exit 1; fi
    grep -qx private .tools/skill-checker
    if git check-ignore -q .tools/skill-checker; then exit 1; fi
    test ! -e "$MARKER"
    rm .tools/skill-checker
    if "$installer" project-tools skill-checker --ensure >log 2>&1; then exit 1; fi
    grep -F 'Archive SHA-256 mismatch.' log
    git check-ignore -q .tools/skill-checker
    rm "$MARKER"
)

# Upgrade the original three-tool installation.
printf '%s\n' '/ai-code-graph' '/ai-code-graph.exe' '/ai-context-packer' '/ai-context-packer.exe' '/.install-*/' '/.olympus-context-tools' \
    '/ai-instruction-checker' '/ai-instruction-checker.exe' '/.olympus-instruction-checker' >.tools/.gitignore
dest=.tools/skill-checker
reject() {
    if "$installer" project-tools skill-checker --ensure >log 2>&1; then exit 1; fi
    grep -F "$1" log || { cat log; exit 1; }
}
reject 'Archive SHA-256 mismatch.'
test -f downloaded
test ! -e "$dest"
git check-ignore -q "$dest"
git check-ignore -q "$dest.exe"

# A version string alone must never authorize an existing executable.
printf '%s\n' '#!/bin/sh' 'touch executed' 'echo "skill-checker 0.1.0"' >original
cp original "$dest"
chmod +x "$dest"
rm downloaded
reject 'Archive SHA-256 mismatch.'
test -f downloaded
test ! -e executed
cmp original "$dest"
rm downloaded
(COMPOSER_DISABLE_NETWORK=1 reject 'Composer disabled network access.')
test ! -e downloaded
git add -f "$dest"
reject 'Ignore ./.tools/skill-checker before installation.'
test ! -e downloaded
cmp original "$dest"
rm "$dest"
ln -s ../original "$dest"
reject 'Refusing a symbolic link'
test ! -e downloaded
