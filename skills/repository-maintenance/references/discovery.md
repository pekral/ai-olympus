# Discover maintenance commands

Work from the verified committed snapshot. Start with `AGENTS.md`, the project's rule and manifest directories, development instructions, and the CI definitions that validate changes to the default branch. For each dependency root, match the committed manifest and lockfile, then trace the commands through named scripts, lifecycle hooks, plugins, and wrappers. Retain the order and working directories. Include test-only setup and cleanup when the check requires them.

- Prefer the explicit project maintenance workflow, then the project's documented instructions and the commands exercised by CI. A published build or deployment workflow can be evidence for a standalone check only when its required setup and test-only scope can be reproduced locally. Keep a custom build when the project defines one.
- Record every command with its source files and the relevant key, target, or workflow step. A documented native package-manager operation may also be established by the matching manifest and committed lockfile. For example, an npm lockfile and npm CI install support `npm ci`. Use the narrowest update the project allows and verify its lockfile behavior. Do not select a package manager from a filename in an unrelated root.
- A script named `test`, `build`, or `update` is a candidate. Read its implementation before selecting it. Exclude release, deployment, write-enabled CI, production configuration, and any command whose effects cannot be confined to the isolated maintenance environment. A command that requires migrations must use the project's disposable test database setup.
- For Composer, trace `config.bump-after-update` and post-update scripts. Use one bump mechanism at most. Preserve production lower bounds for public libraries and when library visibility is unknown. Use a project-supported update that keeps those bounds, with dev-only bumping where explicitly supported. If an automatic production bump cannot be avoided with a verified option or workflow, block the update and name the setting.
- When a required phase is absent, ambiguous, or unsafe, record why in `blockers`. Include any safe, evidenced steps already discovered. A missing phase without a recorded reason is also blocked.
- Never source files, evaluate command strings, load project configuration as code, run package managers, or start CI during discovery. Read only the non-secret sources needed for the plan.

## Plan passed to the package helper

Supply JSON with these fields:

- `revision` is the full commit SHA inspected for this proposal. Regenerate the plan after the target commit changes.
- `default_branch` is the identified branch name, or `null` if unresolved.
- `blockers` is a list of concrete reasons to skip the maintenance pass. An empty list means no discovery blocker was found.
- `steps` has the ordered `install`, `update`, and `verify` command lists. Each entry has `cwd` relative to the repository root, `command` as one exact project command, and `sources` as an object keyed by committed repository-relative file path, with a description of its relevant line, key, or step. Use `.` for the root.

The renderer checks that the cited paths are committed regular files. The agent reading the project establishes what those files actually prescribe. The profile keeps the planned branch and evidence so the maintenance agent can revalidate them at each new default-branch SHA.
