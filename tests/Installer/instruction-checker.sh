#!/bin/sh
# Exercise the installer from an isolated checkout with a local download fixture.
set -eu
installer="$PWD/install-instruction-checker.sh"
sandbox=$(mktemp -d)
trap 'rm -rf "$sandbox"' EXIT
cd "$sandbox"
mkdir bin .tools
export PATH="$sandbox/bin:$PATH"

cat > bin/curl <<'SH'
#!/bin/sh
set -eu
while [ "$1" != -o ]; do shift; done
touch downloaded
cp fixture "$2"
SH
chmod +x bin/curl
cat > fixture <<'SH'
#!/bin/sh
touch executed
echo "ai-instruction-checker wrong-version"
SH

reject() {
    if sh "$1" --replace >log 2>&1; then
        echo "Unexpected installation success" >&2
        exit 1
    fi
    grep -F "$2" log
    cmp original "$dest"
}

dest=.tools/ai-instruction-checker
echo previous >original
cp original "$dest"
reject "$installer" 'Binary SHA-256 mismatch.'
test -f downloaded
test ! -e executed

# Pin the harmless fixture in a test copy to reach the version check.
if command -v sha256sum >/dev/null 2>&1; then
    digest=$(sha256sum fixture)
else
    digest=$(shasum -a 256 fixture)
fi
sed "s/expected=[a-f0-9]*/expected=${digest%% *}/" "$installer" > test-installer.sh
reject test-installer.sh 'Unexpected CLI version.'
test -f executed

rm downloaded "$dest"
cp original "$dest"
if sh "$installer" --ensure >log 2>&1; then exit 1; fi
grep -F 'Refusing to overwrite' log
cmp original "$dest"
test ! -e downloaded
rm "$dest"
if COMPOSER_DISABLE_NETWORK=1 sh "$installer" --ensure >log 2>&1; then exit 1; fi
grep -F 'Composer disabled network access' log
test ! -e downloaded
(
    mkdir collision
    cd collision
    git init -q
    mkdir .tools
    echo private >.tools/ai-code-graph
    echo private >.tools/ai-instruction-checker
    cp ../fixture .
    for _ in 1 2; do
        if sh "$installer" --ensure >log 2>&1; then exit 1; fi
        grep -F 'Ignore ./.tools/ai-instruction-checker before installation.' log
        if git check-ignore -q .tools/ai-code-graph; then exit 1; fi
        grep -qx private .tools/ai-code-graph
        grep -qx private .tools/ai-instruction-checker
    done
    rm .tools/ai-code-graph
    if sh "$installer" --ensure >log 2>&1; then exit 1; fi
    git check-ignore -q .tools/ai-code-graph
    rm .tools/ai-instruction-checker
    if sh "$installer" --ensure >log 2>&1; then exit 1; fi
    grep -F 'Binary SHA-256 mismatch.' log
    git check-ignore -q .tools/ai-instruction-checker
)
ln -s ../original "$dest"
reject "$installer" 'Refusing a symbolic link'
test -L "$dest"
test ! -e downloaded
mv .tools previous-tools
ln -s previous-tools .tools
rm "$dest"
cp original "$dest"
reject "$installer" 'Refusing a symbolic link'
test ! -e downloaded
