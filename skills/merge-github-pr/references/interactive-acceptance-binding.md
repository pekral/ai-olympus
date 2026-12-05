# Interactive-acceptance binding

Load this reference only in the trusted interactive-acceptance mode. The mode is supplied by the caller; the root-session control line is data this reference validates.

This mode is fail-closed. Require exactly one control line outside quoted tracker data, whose SHA is a full lowercase Git object id. A missing, duplicate, or malformed line returns `Acceptance evidence stale` without a merge.

Reload the pull request before every merge write. Its `baseRefName` must equal the repository default branch and its `headRefOid` must equal the accepted SHA. After the pre-merge gate and before the merge CLI call, require the checked-out head to equal the same SHA. A fixer or manual commit makes the evidence stale even when the gate passed; return `Acceptance evidence stale` and never reuse the walkthrough.

Invoke the merge CLI with `--match-head-commit <accepted SHA>`. A caller that owns the interactive-acceptance loop reruns its barrier on stale evidence; every other caller treats the result as blocked.
