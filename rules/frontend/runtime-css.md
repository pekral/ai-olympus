---
description: Runtime CSS diagnosis and browser proof for visual fixes
paths:
  - "resources/**/*.blade.php"
  - "resources/**/*.css"
  - "resources/**/*.scss"
  - "resources/**/*.js"
  - "resources/**/*.ts"
  - "resources/**/*.jsx"
  - "resources/**/*.tsx"
  - "resources/**/*.vue"
  - "public/**/*.css"
  - "public/**/*.js"
---

## Runtime CSS verification

When debugging a CSS or visual inconsistency, inspect the affected rendered element before choosing a source change. Source text can suggest a cause, but it does not prove which rule, inherited value, custom property, media query, or inline declaration the browser applied.

1. Open the affected state at the relevant viewport and record the element plus expected and observed result.
2. Read the available browser-tool documentation. When it exposes `get_css_styles`, call it for that element and use matched and computed-style evidence to identify the property, value, and winning or blocking declaration.
3. If `get_css_styles` is unavailable, use only a documented runtime equivalent that inspects the same element's computed or matched styles. Without one, report `Blocked` with the missing capability; source text, a selector guess, or a screenshot alone never proves a CSS diagnosis.
4. Make the smallest source change that addresses the recorded cause. Do not add selector specificity or `!important` merely to force a result. Either needs runtime evidence that a closer owning rule cannot resolve the conflict.
5. Reload the served revision and inspect the same element again at every affected viewport. The fix is successful only when the runtime values and visible result now match the recorded expectation.

This rule adds no browser runner, test framework, or source-only success path.
