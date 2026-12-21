<!-- Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org -->

## sysPass - Systems Password Manager

[![Build & Test](https://github.com/nuxsmin/sysPass/actions/workflows/feature.yaml/badge.svg?branch=master)](https://github.com/nuxsmin/sysPass/actions/workflows/feature.yaml)  [![Scrutinizer Code Quality](https://scrutinizer-ci.com/g/nuxsmin/sysPass/badges/quality-score.png?b=master)](https://scrutinizer-ci.com/g/nuxsmin/sysPass/?branch=master) [![Backers on Open Collective](https://opencollective.com/sysPass/backers/badge.svg)](#backers) [![Sponsors on Open Collective](https://opencollective.com/sysPass/sponsors/badge.svg)](#sponsors)

[![Average time to resolve an issue](http://isitmaintained.com/badge/resolution/nuxsmin/sysPass.svg)](http://isitmaintained.com/project/nuxsmin/sysPass "Average time to resolve an issue") [![Percentage of issues still open](http://isitmaintained.com/badge/open/nuxsmin/sysPass.svg)](http://isitmaintained.com/project/nuxsmin/sysPass "Percentage of issues still open")

Join us in the Gitter chat room:  [![Join the chat at https://gitter.im/sysPass/Lobby](https://badges.gitter.im/sysPass/Lobby.svg)](https://gitter.im/sysPass/Lobby?utm_source=badge&utm_medium=badge&utm_campaign=pr-badge&utm_content=badge) 

---

PHP web based Password Manager for business and personal use.

- [x] AES-256 encryption in CTR mode
- [x] RSA for sending passwords from forms
- [x] Two factor authentication
- [x] HTML5 and Ajax interface
- [x] Users, groups and profiles management with up to 29 access levels
- [x] MySQL, OpenLDAP and Active Directory authentication
- [x] Tags, custom fields, public links, private accounts, favorites, history, etc.
- [x] Activity notifications by email and in-app, and event log
- [x] Multilanguage
- [x] JSON-RPC API

## Requirements

- PHP 8.3, 8.4 or 8.5 (`>=8.3 <8.6`). Composer requires `pdo`, `dom`, `gd`, `iconv`, `json`, `gettext`, `fileinfo`, `zlib`, `libxml` and `mbstring`. The MySQL/MariaDB connection also needs `pdo_mysql`. LDAP authentication needs `ldap`. The supplied development image and CI additionally enable `intl`. See `composer.json` and `composer.lock` for dependency constraints.
- MySQL or MariaDB.

Installation instructions and documentation at Doc https://doc.syspass.org

## Warm the Web template cache

After installing Composer dependencies and placing the release at its final
path, run [the warmup command](scripts/warmup-latte.php) from the release root
before routing traffic to it. Run it as the Web process user with the same PHP
version and process environment, including the same absolute `CACHE_PATH` if
overridden. Repeat for each independent cache.

```sh
php scripts/warmup-latte.php
```

The command uses the [Web sandbox](app/modules/web/module.php) to compile all
shipped `material-blue` templates without rendering them. It requires PHP's
tokenizer extension and write access to `CACHE_PATH/latte/<normalized version>`
(default root `app/cache`). Keep this cache outside the template tree and
writable only by trusted users. Stop deployment on a nonzero exit, correct the
reported error and retry before serving requests.

Template paths affect cache keys. Production reuses existing files without
checking for source changes. If replacing templates under the same release
version, use a fresh cache root for the new deployment or clear only that
version's Latte directory while it is offline, then warm it again. Earlier
release directories remain available for rollback.

## Contributor documentation

Use the [documentation index](docs/README.md) to find operational, contributor
and historical material, including audit verification limits.

Start with [AGENTS.md](AGENTS.md), [domain vocabulary](CONTEXT.md) and the
[architecture decisions](docs/adr/). For verification, read the
[testing workflow](docs/agents/testing.md), [test environment](docs/agents/testing-environment.md)
and [linting guide](docs/agents/linting.md). Keep guidance current using the
[documentation maintenance workflow](docs/agents/documentation.md).

Accepted ADRs include migration targets. The Web module uses Klein and renders
all theme templates with Latte. [LatteView](app/modules/web/Mvc/View/LatteView.php)
collects presenter inputs and selects the content and layout.
[LatteRenderer](app/modules/web/Mvc/View/LatteRenderer.php) prepares a typed
View Model per template and keeps nested output typed as `Latte\Runtime\Html`.
The Web process needs write access to the [template cache](#warm-the-web-template-cache).
Template changes within a release refresh automatically only in debug mode.

The repository tracks minified JavaScript bundles. After editing their sources,
run `npm run build` using [the asset build script](scripts/build-assets.sh) and
include the corresponding bundle changes. Generated source maps are ignored.
The Web runtime does not need Node.js.

----

This software is published under GNU GPLv3 license. For details about that, there is
a copy on 'COPYING' file.

----

https://syspass.org

https://doc.syspass.org

https://github.com/nuxsmin/sysPass

https://hub.docker.com/r/nuxsmin/docker-syspass/

## Contributors

This project exists thanks to all the people who contribute. 
<a href="https://github.com/nuxsmin/sysPass/graphs/contributors"><img src="https://opencollective.com/sysPass/contributors.svg?width=890&button=false" /></a>


## Backers

Thank you to all our backers! 🙏 [[Become a backer](https://opencollective.com/sysPass#backer)]

<a href="https://opencollective.com/sysPass#backers" target="_blank"><img src="https://opencollective.com/sysPass/backers.svg?width=890"></a>


## Sponsors

Support this project by becoming a sponsor. Your logo will show up here with a link to your website. [[Become a sponsor](https://opencollective.com/sysPass#sponsor)]

<a href="https://opencollective.com/sysPass/sponsor/0/website" target="_blank"><img src="https://opencollective.com/sysPass/sponsor/0/avatar.svg"></a>
<a href="https://opencollective.com/sysPass/sponsor/1/website" target="_blank"><img src="https://opencollective.com/sysPass/sponsor/1/avatar.svg"></a>
<a href="https://opencollective.com/sysPass/sponsor/2/website" target="_blank"><img src="https://opencollective.com/sysPass/sponsor/2/avatar.svg"></a>
<a href="https://opencollective.com/sysPass/sponsor/3/website" target="_blank"><img src="https://opencollective.com/sysPass/sponsor/3/avatar.svg"></a>
<a href="https://opencollective.com/sysPass/sponsor/4/website" target="_blank"><img src="https://opencollective.com/sysPass/sponsor/4/avatar.svg"></a>
<a href="https://opencollective.com/sysPass/sponsor/5/website" target="_blank"><img src="https://opencollective.com/sysPass/sponsor/5/avatar.svg"></a>
<a href="https://opencollective.com/sysPass/sponsor/6/website" target="_blank"><img src="https://opencollective.com/sysPass/sponsor/6/avatar.svg"></a>
<a href="https://opencollective.com/sysPass/sponsor/7/website" target="_blank"><img src="https://opencollective.com/sysPass/sponsor/7/avatar.svg"></a>
<a href="https://opencollective.com/sysPass/sponsor/8/website" target="_blank"><img src="https://opencollective.com/sysPass/sponsor/8/avatar.svg"></a>
<a href="https://opencollective.com/sysPass/sponsor/9/website" target="_blank"><img src="https://opencollective.com/sysPass/sponsor/9/avatar.svg"></a>

---

Though it would be preferable to ask or report issues through GitHub's website, you can reach me out by email (eg. CVEs, contribution, etc.): nuxsmin[a_t]syspass[d_o_t]org
