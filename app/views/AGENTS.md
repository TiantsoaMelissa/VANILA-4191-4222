# AGENTS — Views (Twig)

Read root [AGENTS.md](../../AGENTS.md) first. Security: [SECURITY.md](../../SECURITY.md).

## Purpose

HTML (and fragments) only. **Twig** under `app/views/`. No PHP view files for new UI.

## Nuances (easy to get wrong)

1. **Engine:** Twig is registered in `services.php`. Controllers call `$app->render('name', $data)` which maps to Twig (`.twig` optional in the name).
2. **Layout:** extend `layout.twig` for full pages:

   ```twig
   {% extends 'layout.twig' %}
   {% block title %}…{% endblock %}
   {% block body %}…{% endblock %}
   ```

3. **Globals available:** `csp_nonce`, `app_env`, `base_url` (from services). Prefer these over hardcoding hosts.
4. **Escaping:** Twig escapes by default. **Do not** use `|raw` unless content is trusted and you accept XSS risk (see SECURITY.md).
5. **No business logic:** no DB calls, no `$_ENV`, no Flight facades in templates. Pass data from the controller.
6. **Links:** `{{ base_url }}posts` — Twig global is always normalized with a trailing slash (`Config::baseUrl()`), so `/` or `/myapp` both join correctly.
7. **CSP:** if you add inline `<script>` or `<style>`, attach `nonce="{{ csp_nonce }}"` and keep `SecurityHeadersMiddleware` in mind.
8. **Typographie :** deux voix seulement, definies dans `public/assets/css/vanila.css`.
   `--font-ui` = **Fredoka en bold** (interface : titres de section, boutons, libelles,
   en-tetes de tableau, badges, et **tous les chiffres** : compteurs, montants, totaux)
   et `--font-display` = **Playfair Display en italique** (titres de page `h1`,
   surtitres `.eyebrow`, noms de produits, signature VANILA).
   Les fichiers `.woff2` sont auto-heberges sous `public/assets/fonts/` : la CSP
   n'autorise que `'self'`, un `<link>` Google Fonts serait bloque. N'ajoute pas
   une troisieme police ni un CDN de polices.
9. **Cache:** production uses `app/cache/twig`; debug disables cache. Do not commit compiled cache artifacts.
10. **Partials:** use `{% include %}` / `{% embed %}`; keep names clear (`posts/_row.twig`).
11. **JSON APIs** do not use Twig — controllers return `$app->json(...)`.

## Do not

- Add Latte, Blade, or raw PHP templates as a second system.
- Put secrets or env dumps in templates for “debugging” on shared environments.
- Disable autoescape globally.
