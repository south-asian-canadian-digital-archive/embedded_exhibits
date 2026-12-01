# Embedded Exhibits

Shows exhibits built in GitHub repositories inside Drupal pages, below the
site's header and above its footer, without iframes.

Each exhibit page is rendered to HTML when the exhibit is built. Drupal places
that HTML in the page response inside a
[declarative shadow root](https://developer.mozilla.org/en-US/docs/Web/HTML/Reference/Elements/template#shadowrootmode)
(`<template shadowrootmode="open">`), so:

- the text is in the HTML: search engines, link previews and visitors without
  JavaScript get the content, not an empty element;
- the exhibit's CSS and the site's CSS cannot affect each other;
- the exhibit's script then hydrates the page and makes it interactive.

Exhibits are made from the companion template,
[exhibit-template](https://github.com/south-asian-canadian-digital-archive/exhibit-template)
(Svelte). Any build that follows the same contract works (see *Build contract*).

## How it works

1. Add an **Embedded exhibit** field to a content type and enter a GitHub
   repository (`owner/name` or its URL) and its build branch (default `build`).
2. On save, the site:
   - creates a webhook on the repository for push events (needs a token);
   - downloads the head of the build branch, checks it and publishes it.
3. Every push to the build branch calls the webhook. The site checks the
   signature, then downloads and publishes the new head of the branch.
4. When no content shows a repository any more (the node is deleted, or its
   field cleared or pointed elsewhere), the site removes its webhook from the
   repository. The releases stay on disk: the exhibit is listed under
   *Unlinked exhibits* on the settings page until you delete them there or
   with `drush embedded-exhibits:purge`.

## Rolling back

The last few releases of each exhibit stay on disk (*Releases kept on disk per
exhibit*, default 3). To show an older one, pick it under *Live release* on the
settings page and press *Switch to the selected releases*, or run
`drush exrb owner/name` (one release back) or `drush exrb owner/name --to=<commit>`.
Nothing is downloaded. The next push to the build branch publishes its newest
build again, so to stay on an older version, revert the change in the
repository.

Releases are stored in `public://embedded_exhibits/<repository>/<commit>/`
and served by the web server. Switching to a new release is one state write;
older releases are deleted after a configurable number.

Pages after the first one live under the entity's URL alias:
`/exhibits/my-exhibit` is the first page, `/exhibits/my-exhibit/chapter-1`
the next. (This works for nodes.)

## Setup

1. Enable the module and go to *Configuration → Web services → Embedded exhibits*
   (`/admin/config/services/embedded-exhibits`).
2. **Allowed GitHub accounts:** the organisations or users whose repositories
   may be used. Repositories from anyone else are refused, in the field and in
   the webhook.
3. **GitHub token:** a fine-grained personal access token for those accounts
   with the repository permissions *Webhooks: read and write* and
   *Contents: read*.
   Without a token, add the webhook by hand: payload URL as shown on the
   settings page, content type `application/json`, the push event, and the
   secret from `drush php:eval "echo \\Drupal::service('embedded_exhibits.secrets')->webhookSecret();"`.
4. Add an *Embedded exhibit* field to a content type.

The token and the webhook secret are stored in state, never in config, so
they are not exported. To set them per environment instead, use settings.php:

```php
$settings['embedded_exhibits']['github_token'] = getenv('EXHIBITS_GITHUB_TOKEN');
$settings['embedded_exhibits']['webhook_secret'] = getenv('EXHIBITS_WEBHOOK_SECRET');
```

Branch protection is not set up by the module. Add an organisation ruleset
on GitHub that blocks force pushes to, and deletion of, the default branch and
the build branch of the exhibit repositories.

## Build contract

A build is the content of the build branch:

- `exhibit.json` (schema 1): `tag` (custom element name), `entry` (the
  module script), optional `globalCss` (loaded into the document, for
  `@font-face`), and `pages`: a list of `{path, file, title, description}`
  where `path` is `""` for the first page and `file` is under `pages/`.
- `pages/*.html`: each page's HTML, placed inside the shadow root.
- Asset URLs written with the placeholder `/__EXHIBIT_ASSET_BASE__/`; the
  module replaces it with the release URL when it publishes.
- Links between pages written with the placeholder `__EXHIBIT_PAGE_BASE__`;
  the module replaces it with the entity's URL when it renders.
- Only web file types (HTML, CSS, JS, JSON, images, fonts, audio, video,
  subtitles, PDF). No links, no other files.

## Security

The exhibit's HTML and JavaScript run on the site's own origin, with the
visitor's session. Treat write access to an exhibit repository like the
permission to add JavaScript to the site:

- allow only accounts you control;
- protect the default and build branches with an organisation ruleset (no
  force pushes or deletion), and limit who can push to the repositories;
- protect the token: it can change webhooks on every repository it covers.

The module refuses archives with links or unknown file types, checks paths,
limits the size, verifies the webhook's HMAC signature, and always deploys the
head of the branch (so an old delivery cannot roll an exhibit back).

## Drush

```bash
drush embedded-exhibits:status                 # (exs) what is live, last results
drush embedded-exhibits:deploy owner/name      # (exd) publish the head of the build branch
drush exd owner/name --from=/path/to/dist      # publish a local build (development)
drush embedded-exhibits:provision owner/name   # (exp) create/update webhook
drush embedded-exhibits:releases owner/name    # (exr) releases kept on disk
drush embedded-exhibits:rollback owner/name    # (exrb) show the release before the live one
drush embedded-exhibits:purge owner/name       # delete the releases of an unlinked exhibit
drush embedded-exhibits:run-queue              # run queued deploys now
```

Deploys requested by the webhook run right after the response is sent, with
cron as the fallback.
