---
title: "Preparing for Twig 4"
description: "Total CMS 3.8 moves to Twig 4. Find the templates that use features Twig 4 removes, and fix each one before you update."
related:
  - twig/overview
  - twig/playground
  - twig/recipes
audience: intermediate
updated: 2026-11-28
---

# Preparing for Twig 4

Total CMS 3.8 moves to Twig 4. Twig 4 removes some features that Twig 3 still accepts, so a template that uses one of them stops working after the update. Most templates need no changes. This page shows how to find the ones that do, and how to fix each problem.

Total CMS 3.7 finds these problems for you, so you can fix them before 3.8 arrives.

## Find the problems

Total CMS checks your templates in four ways:

- **When you update Total CMS**: the first dashboard visit after an update checks every template.
- **When you save a template**: the builder checks the template again as you save it.
- **While pages render**: some problems only show when a page runs, such as a macro called with an extra argument. Total CMS records these as visitors view your pages.
- **While you edit**: the builder editor and the Twig Playground show a warning above your work. The builder preview updates the warning without a save.

When a template has a problem, the dashboard shows it under **Needs Attention**. Only admins see it.

### The Twig 4 readiness report

Go to **Utilities → Twig Debugger**. The **Twig 4 readiness** report lists each template with its problems. For each one it shows:

- What the problem is, and how to fix it.
- The line number.
- Twig's own message. It names the exact operator, macro or argument.
- For a problem seen while a page rendered: how many times it was seen, when, and on which page.

**Check all templates** checks every template again. **Clear page reports** forgets the problems that pages recorded. Use it after you fix them. A problem that is still there comes back the next time its page renders.

Some templates are not files: Stacks pages, emails and Data View templates render Twig text directly. The report lists these as "Twig text rendered by a page" with the page they were seen on.

### From the command line

```bash
tcms twig:check          # check every template and list the problems
tcms twig:check --json   # the same, for scripts
```

The command fails (exit code 1) when it finds a problem. You can use it to stop a deploy.

## Fix each problem

### Operator order changes

Twig 4 groups some operators differently. A template that mixes them without parentheses gives a different result. Add parentheses to make the order explicit.

```twig
{# Before #}
{{ 'Total: ' ~ price + tax }}
{{ title ?? 'Untitled' ~ ' | Site' }}
{{ not a * b }}
{{ -1|abs }}

{# After #}
{{ 'Total: ' ~ (price + tax) }}
{{ (title ?? 'Untitled') ~ ' | Site' }}
{{ not (a * b) }}
{{ (-1)|abs }}
```

### The spaceless filter is gone

Remove `spaceless` and use whitespace control instead. A `-` inside a tag removes the whitespace on that side.

```twig
{# Before #}
{% apply spaceless %}
  <ul>
    <li>{{ item }}</li>
  </ul>
{% endapply %}

{# After #}
<ul>
  {%- for item in items -%}
    <li>{{ item }}</li>
  {%- endfor -%}
</ul>
```

### Macro arguments must match

Twig 4 throws an error when a macro gets an argument it does not declare, or does not get one it needs.

```twig
{% macro card(title, image) %}…{% endmacro %}

{# Too many arguments: Twig 4 throws #}
{{ _self.card('Hello', photo, 'large') }}

{# A missing argument with no default: Twig 4 throws #}
{{ _self.card('Hello') }}
```

To fix it, either pass exactly the arguments the macro declares, or change the macro:

```twig
{# Give optional arguments a default #}
{% macro card(title, image = null) %}…{% endmacro %}

{# Accept extra arguments with a final variadic argument #}
{% macro card(title, image = null, ...options) %}…{% endmacro %}
```

The implicit `varargs` variable is gone too. Use a variadic argument like `...options` instead.

### Macro names are case-sensitive

Call a macro exactly as it is defined. `{{ forms.inputField() }}` no longer finds a macro defined as `inputfield`.

### Macros need parentheses

Call a macro with parentheses, even when it has no arguments. Test it with `defined` without them.

```twig
{{ macros.footer() }}
{% if macros.footer is defined %}…{% endif %}
```

### extends, use and macro only at the top level

Twig 4 only allows `extends`, `use` and `macro` at the top level of a template, not inside `if`, `block` or another tag.

```twig
{# Before #}
{% if showCards %}
  {% macro card(title) %}…{% endmacro %}
{% endif %}

{# After #}
{% macro card(title) %}…{% endmacro %}
```

To pick a layout by condition, put the condition in the `extends` expression:

```twig
{% extends isAmp ? 'layouts/amp.twig' : 'layouts/base.twig' %}
```

### An extra backslash in a string

Twig 3 ignores a backslash before a character that needs no escaping. Twig 4 keeps it. Remove the backslash: `'Joe\'s'` is fine, but `'\#tag'` becomes `'#tag'`.

### The sandbox tag is gone

Twig 4 removes the `sandbox` tag. Remove it from the template.

## Your own extensions

If you build Total CMS extensions with their own Twig code, check them too. Twig 4 changes some of the PHP interfaces for Twig extensions, token parsers and nodes. The report already includes problems in your extension's templates.
