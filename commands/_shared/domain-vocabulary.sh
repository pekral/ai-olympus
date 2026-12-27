#!/usr/bin/env bash
skill_root="$("$HOME/.local/bin/ai-team" skill-root "${BASH_SOURCE[0]}")" || exit 3
if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
  exec bash "$skill_root/_shared/domain-vocabulary.sh" "$@"
fi
# shellcheck source=../../skills/_shared/domain-vocabulary.sh
source "$skill_root/_shared/domain-vocabulary.sh"
