---
name: frontend-a11y
description: "Use when building or reviewing accessible UI in a Laravel app — semantic Blade markup, accessible forms, keyboard navigation with Alpine, focus and live-region management for Livewire updates, contrast, and Filament accessibility."
license: MIT
metadata:
  author: "Petr Král (pekral.cz)"
---

## Constraints
- Apply `@rules/laravel/livewire.md` — keep Blade presentation-only; use `wire:model` for bindings; components stay slim.
- Apply `@rules/laravel/filament.md` — reuse Filament's built-in accessible form/action components rather than rebuilding them.
- Apply `@rules/security/frontend.md` — sanitize any dynamic content before DOM insertion; prefer `textContent`/`setAttribute` over `innerHTML`.
- Stack is Blade + Livewire + Alpine.js + Filament + Tailwind. No React/Vue/Next — never output `useState`/`useEffect`/`useRef`/JSX.

## Modes

This skill runs in one of two modes, selected by the caller via `MODE` (default `build`):

- **`build` (default)** — full accessibility work: write and correct Blade markup, add ARIA attributes and focus management, and adjust Alpine keyboard handlers. Every section below behaves as written unless it is explicitly flagged for `MODE=cr`.
- **`cr` (read-only lens — invoked by `@skills/code-review/SKILL.md`, `code-review-github`, `code-review-jira`, and `code-review-bugsnag` when the diff touches a frontend surface)** — **never modify a view or a component, never author a test, never stage / commit / push, never run fixers or checkers, and never chain a follow-up review.** Scope the analysis to the lines added or modified by the PR diff and return the findings as markdown only, carrying the reproducer fields the CR folds into its standard Critical / Moderate buckets.
Every instruction below that would touch a file — add, connect, replace, trap, announce, or any other such verb — is emitted as a written proposal carrying a concrete Blade / Alpine snippet, never applied to the project. The snippet reaches the fixing agent through the review handoff only; the published review states the proposal in plain sentences, and shows code only as the suggested code of a finding: the corrected code of the finding's lines (`@rules/code-review/general.md` *A review carries no code*). The Checklist at the end of this file is the walk-through: run it against the changed markup and raise one finding per unmet item.

> **What this lens owns in a CR:** every accessibility finding on the diff — semantic markup, label / error association, keyboard operability, focus management, live-region announcement of Livewire updates, and contrast of the token pairs the markup uses. It is the **sole** owner of that surface: `@skills/frontend-patterns/SKILL.md` and `@skills/design-system/SKILL.md` defer here rather than raising an accessibility finding of their own.

## Use when
- Building or reviewing forms (`<input>`, `<select>`, `<textarea>`).
- Creating interactive elements (modals, dropdowns, tabs, tooltips) with Alpine.
- Adding `<div>`/`<span>` with `wire:click` or `x-on:click` instead of a button.
- Adding any `aria-*` attribute.
- Managing focus or announcing async updates after a Livewire round-trip.
- Acting on accessibility feedback from a review tool.

---

## Form accessibility

Missing `for`/`id` pairing and disconnected error messages are the most commonly flagged issues. Livewire's `@error` directive pairs naturally with `aria-describedby`.

### Label connection

```blade
{{-- BAD: no association --}}
<label>Email</label>
<input type="email" wire:model="email">

{{-- GOOD: for matches id --}}
<label for="email">Email</label>
<input id="email" type="email" wire:model="email">
```

### Required fields

```blade
{{-- visual asterisk hidden from SR; required + aria-required convey state --}}
<label for="email">Email <span aria-hidden="true">*</span></label>
<input id="email" type="email" required aria-required="true" wire:model="email">
```

### Error association with Livewire

```blade
<form wire:submit="save">
    <label for="email">Email <span aria-hidden="true">*</span></label>
    <p id="email-hint">Use the address that receives account messages.</p>
    <input
        id="email"
        type="email"
        wire:model.blur="email"
        autocomplete="email"
        aria-describedby="email-hint @error('email') email-error @enderror"
        @error('email') aria-invalid="true" @enderror
    >
    <div id="email-error">
        @error('email')
            <p role="alert" class="text-danger">{{ $message }}</p>
        @enderror
    </div>

    <button type="submit" wire:loading.attr="disabled" wire:target="save">Save</button>
</form>
```

Keep the error container in the DOM and add its ID to `aria-describedby` only while server validation reports an error. On the next valid submit, Livewire removes the error text and `aria-invalid`; do not move focus to a success banner. Use `fieldset`/`legend` to group related controls (radio sets, address blocks).

**Filament v4 forms** generate label, description, validation-error, and required-field associations for their native components. Reuse them rather than rebuilding the markup. A custom `aria-describedby` attribute can replace generated IDs, so preserve the generated description IDs, inspect the rendered field, and verify the installed Filament version before extending the attribute.

---

## ARIA — only when native HTML is insufficient

Wrong ARIA is worse than none.

```blade
{{-- aria-label: when no visible text exists --}}
<button type="button" aria-label="Close" wire:click="close">
    <x-heroicon-o-x-mark aria-hidden="true" class="h-5 w-5" />
</button>

{{-- aria-labelledby: when a visible heading exists --}}
<section aria-labelledby="orders-title">
    <h2 id="orders-title">Recent Orders</h2>
</section>
```

Expandable trigger:

```blade
<button type="button" aria-expanded="false" aria-controls="panel"
        x-data x-on:click="$el.setAttribute('aria-expanded', $el.getAttribute('aria-expanded') === 'true' ? 'false' : 'true')">
    Details
</button>
<div id="panel" x-show="open" hidden>…</div>
```

---

## Keyboard navigation with Alpine

Every interactive element must be reachable and operable by keyboard alone. Build custom widgets with Alpine event modifiers.

```blade
<div x-data="{ open: false, active: 0, options: @js($options) }"
     role="combobox" :aria-expanded="open" aria-haspopup="listbox" tabindex="0"
     x-on:keydown.arrow-down.prevent="active = Math.min(active + 1, options.length - 1)"
     x-on:keydown.arrow-up.prevent="active = Math.max(active - 1, 0)"
     x-on:keydown.enter.prevent="$wire.select(options[active]); open = false"
     x-on:keydown.escape="open = false"
     x-on:click="open = !open">
    <span x-text="options[active]"></span>
    <ul x-show="open" role="listbox">
        <template x-for="(opt, i) in options" :key="opt">
            <li role="option" :aria-selected="i === active" x-text="opt"
                x-on:click="$wire.select(opt); open = false"></li>
        </template>
    </ul>
</div>
```

### Modal / dialog with focus trap

```blade
<div x-data="{ open: false, close() { this.open = false } }">
    <button type="button" x-ref="opener" x-on:click="open = true">Edit profile</button>

    <div x-show="open" x-cloak
         role="dialog" aria-modal="true" aria-labelledby="profile-modal-title"
         x-on:keydown.escape.window="close()"
         x-trap.inert.noscroll="open">
        <h2 id="profile-modal-title">Edit profile</h2>
        {{ $slot }}
        <button type="button" x-on:click="close()">Close</button>
    </div>
</div>
```

`x-trap` from the official Alpine Focus plugin cycles Tab/Shift+Tab inside the dialog and restores focus to the opener by default. Check the real interaction: if a Livewire update removes the opener, focus the logical next control instead. Filament v4 native modals already manage their focus trap and restore focus by default; do not duplicate that behaviour unless custom modal code changes it.

---

## Focus & live regions for Livewire updates

A Livewire request morphs DOM fragments. Focus and announcements must survive that update.

- **Loading feedback:** `wire:loading` / `wire:target` toggle visible state without script.
- **Announce async results** with a polite live region so screen readers hear them:

```blade
{{-- Render this container before the request can put text in it. --}}
<div role="status" aria-atomic="true" class="sr-only">
    <span wire:loading wire:target="save">Saving…</span>
    @if (session('status'))
        <span>{{ session('status') }}</span>
    @endif
</div>
```

- **Urgent errors** use `aria-live="assertive"` (or `role="alert"`), nothing else.
- **Return focus after a modal closes** — use `x-trap` or focus the trigger yourself; when that trigger no longer exists, focus the logical next control.
- **Preserve focus across re-render** — Livewire normally retains stable DOM state. Use a persistent wrapper around conditionally-created controls, and use `wire:key` for changing or re-ordered collections; a key alone does not guarantee focus preservation.
- **Disable controls during requests** with `wire:loading.attr="disabled"` so double-submits are blocked accessibly.

---

## Images, icons, contrast, motion

```blade
<img src="/decoration.png" alt="" aria-hidden="true">                {{-- decorative --}}
<img src="/chart.png" alt="Revenue rose 23% from Jan to Mar">       {{-- meaningful --}}
<button type="button" aria-label="Delete"><x-heroicon-o-trash aria-hidden="true" /></button>
```

- **Contrast:** ensure Tailwind text/background token pairs meet WCAG AA (4.5:1 body, 3:1 large). Verify both light and `dark:` variants. Never rely on color alone to convey state — pair with text or an icon.
- **Reduced motion:** gate animation with Tailwind's `motion-safe:`/`motion-reduce:` variants instead of always-on transitions.

```blade
<div class="transition-transform motion-reduce:transition-none">…</div>
```

For Alpine transitions, branch on the media query:

```blade
<div x-data="{ reduce: window.matchMedia('(prefers-reduced-motion: reduce)').matches }"
     x-transition:enter="reduce ? '' : 'transition duration-300'">…</div>
```

---

## WCAG 2.2 success criteria

These criteria are the ones templated Blade/Livewire UI most often misses. They complement the patterns above.

### Target size — SC 2.5.8 (AA)

Interactive pointer targets must be at least **24×24 CSS px**. An undersized target meets the spacing exception only when a 24 CSS-pixel-diameter circle centred on its bounding box intersects neither another target nor the circle around another undersized target. The other normative exceptions are an equivalent compliant control on the same page, inline text constrained by its line height, an unmodified user-agent control, and an essential or legally required presentation. Icon-only buttons and tight table-row actions are the usual offenders.

```blade
{{-- BAD: 16px hit area --}}
<button type="button" class="h-4 w-4" aria-label="Edit" wire:click="edit">
    <x-heroicon-o-pencil aria-hidden="true" />
</button>

{{-- GOOD: 24px minimum hit area (padding counts toward the target) --}}
<button type="button" class="h-6 w-6 p-1 -m-1" aria-label="Edit" wire:click="edit">
    <x-heroicon-o-pencil aria-hidden="true" class="h-4 w-4" />
</button>
```

### Focus visible — SC 2.4.7 (AA)

Every focusable element needs a clearly visible focus indicator. Never strip the outline without replacing it; prefer `focus-visible:` so the ring shows for keyboard users without firing on mouse click.

```blade
{{-- BAD: focus removed, keyboard users lose their place --}}
<button class="focus:outline-none" wire:click="save">Save</button>

{{-- GOOD: high-contrast ring, keyboard-only --}}
<button class="focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-600 focus-visible:ring-offset-2"
        wire:click="save">Save</button>
```

### Focus not obscured — SC 2.4.11 (AA)

SC 2.4.7 checks that a focus indicator is visible. SC 2.4.11 separately requires that author-created content does not completely hide the focused component. Test keyboard scrolling with sticky headers, fixed action bars, popovers, and open dialogs at the supported viewport sizes. Give the scrolling container enough `scroll-padding` or the focused target enough `scroll-margin` for the fixed UI; do not treat a visible ring behind a header as passing.

### Redundant entry — SC 3.3.7 (A)

Within one process (multi-step form, checkout) never ask the user to re-enter information they already provided. Persist it on the Livewire component (or session) and prefill, offering an explicit "same as …" shortcut instead of a blank field.

```blade
<label><input type="checkbox" wire:model.live="billingSameAsShipping"> Billing address same as shipping</label>
@unless ($billingSameAsShipping)
    {{-- billing fields, prefilled from the shipping step --}}
@endunless
```

### Dragging movements — SC 2.5.7 (AA)

Any drag-to-reorder/drag-to-move interaction must have a single-pointer alternative (move up/down buttons or a position field), so users who cannot drag can still operate it.

```blade
<li>
    {{ $item->name }}
    <button type="button" aria-label="Move up" wire:click="moveUp({{ $item->id }})"><x-heroicon-o-arrow-up aria-hidden="true" /></button>
    <button type="button" aria-label="Move down" wire:click="moveDown({{ $item->id }})"><x-heroicon-o-arrow-down aria-hidden="true" /></button>
</li>
```

### Error suggestions — SC 3.3.3 (AA)

When validation fails and a fix is known, the message must suggest the correction, not just report invalidity. Keep the suggestion generic enough not to leak sensitive data (see `@rules/security/backend.md`).

```php
// BAD: 'date' => 'Invalid value.'
// GOOD: 'date' => 'Enter the date as YYYY-MM-DD, e.g. 2026-06-15.'
```

---

## Reproducible keyboard and dynamic-state checks

Run this short walkthrough in the host project. An automated scan cannot prove the interaction or a screen reader announcement.

1. Tab to a dialog trigger, press Enter or Space, and confirm focus enters the dialog. Tab and Shift+Tab must stay inside it; Escape and Close must return focus to the trigger, or to the logical next control when that trigger disappeared.
2. Submit the form with an invalid server-side value. Confirm the field has `aria-invalid`, its error is announced and associated through `aria-describedby`, and focus stays where the user can correct the value. Correct it and submit again; confirm the error is removed and the persistent status region announces the result without receiving focus.
3. Use only Tab and Shift+Tab to reach every control after a Livewire update. Confirm a fixed header, action bar, popover, or dialog never completely covers the focused control.
4. Repeat the dialog and validation flow with the screen reader and browser combinations the host project supports. Record unsupported combinations as a verification gap, not as a pass.

### Playwright + axe for a concrete invalid state

Use this only in a consuming project that already has Playwright and `@axe-core/playwright`; this skill does not add either dependency. The scan proves the rendered invalid state has no axe violation in the form. It does not replace the manual walkthrough above.

```ts
import { expect, test } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

test('registration exposes the server validation error', async ({ page }) => {
    await page.goto('/register');
    await page.getByLabel('Email').fill('not-an-email');
    await page.getByRole('button', { name: 'Create account' }).click();

    await expect(page.getByRole('alert')).toContainText('Enter a valid email address.');
    await expect(page.getByLabel('Email')).toHaveAttribute('aria-describedby', /email-error/);

    const results = await new AxeBuilder({ page }).include('form').analyze();
    expect(results.violations).toEqual([]);
});
```

---

## Anti-patterns

```blade
<div wire:click="save">Save</div>                  {{-- non-interactive element with handler --}}
<div aria-label="Navigation">…</div>               {{-- aria-label on element with no role --}}
<input placeholder="Email">                        {{-- placeholder used instead of label --}}
<button tabindex="3">Submit</button>               {{-- positive tabindex breaks tab order --}}
<button aria-hidden="true">Open</button>           {{-- aria-hidden on a focusable element --}}
```

---

## Checklist

- [ ] Every `<input>`/`<select>`/`<textarea>` has a connected `<label for>`.
- [ ] Server-validation errors link via `@error` → `aria-describedby`, carry `role="alert"`, and are removed after a corrected submit.
- [ ] No `wire:click`/`x-on:click` on a `<div>`/`<span>` without role, `tabindex`, and key handling.
- [ ] Icon-only buttons have `aria-label`; their icons are `aria-hidden`.
- [ ] Decorative images use `alt=""` and `aria-hidden="true"`.
- [ ] Modals trap focus and restore it on close (`x-trap` or manual save/restore); native Filament modal focus behaviour is not duplicated.
- [ ] Async Livewire results announce through a status container that exists before its text; controls disable during requests.
- [ ] Livewire conditionals retain a stable wrapper; changing collections use `wire:key`; focus is checked after updates.
- [ ] Token color pairs meet AA contrast in light and dark; state is not color-only.
- [ ] Animations respect `motion-reduce:` / `prefers-reduced-motion`.
- [ ] Interactive targets are at least 24×24 CSS px, or their documented SC 2.5.8 exception is satisfied; the spacing exception uses the 24 CSS-pixel circle non-intersection test.
- [ ] Focus indicators are visible via `focus-visible:` and never stripped without replacement (SC 2.4.7).
- [ ] Sticky or overlaying UI never completely obscures the focused control after keyboard scroll (SC 2.4.11).
- [ ] Multi-step flows never re-ask data already entered (SC 3.3.7).
- [ ] Drag-to-reorder interactions have a single-pointer alternative (SC 2.5.7).
- [ ] Validation messages suggest the correction without leaking sensitive data (SC 3.3.3).
- [ ] Filament's generated accessibility attributes are left intact.
- [ ] The manual dialog, invalid-submit, corrected-submit, and screen-reader walkthrough is recorded for the host project.

---

## References

- [WCAG 2.2 — Target Size (Minimum) (2.5.8)](https://www.w3.org/TR/WCAG22/#target-size-minimum)
- [WCAG 2.2 — Focus Visible (2.4.7)](https://www.w3.org/TR/WCAG22/#focus-visible)
- [WCAG 2.2 — Focus Not Obscured (Minimum) (2.4.11)](https://www.w3.org/TR/WCAG22/#focus-not-obscured-minimum)
- [WCAG 2.2 — Status Messages (4.1.3)](https://www.w3.org/TR/WCAG22/#status-messages)
- [WAI-ARIA Authoring Practices — Modal Dialog](https://www.w3.org/WAI/ARIA/apg/patterns/dialog-modal/)
- [Livewire 3 — Morphing](https://livewire.laravel.com/docs/3.x/morphing)
- [Filament 4 — Form field accessibility](https://filamentphp.com/docs/4.x/forms/overview#associating-instructions-and-validation-errors-with-inputs)
- [Playwright — Accessibility testing](https://playwright.dev/docs/accessibility-testing)
