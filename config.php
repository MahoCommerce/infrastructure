<?php

/**
 * Source of truth for org sync.
 *
 * `defaults` apply to every non-archived repo in the org (discovered from the
 * API), so new repos are covered automatically. `groups` add files for a named
 * subset; `repos` overrides a single repo. `files` merge across layers, so a
 * group adds to the defaults rather than replacing them.
 *
 * SPDX-FileCopyrightText: 2026 Maho <https://mahocommerce.com>
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

use Maho\Infra\CiMatrix;
use Maho\Infra\ComposerPolicy;
use Maho\Infra\Dependabot;
use Maho\Infra\GitHub;
use Maho\Infra\SecurityPolicy;

// PHP versions the version-sensitive CI checks run against, mirroring maho.
$phpCiVersions = ['8.5', '8.6'];

// The org PHP floor. `$phpFloor` is the composer.json constraint and
// `$phpPlatform` the exact version Composer resolves against. `$phpCiFloor` is
// the version the workflows that run once (lint) are pinned to: setup-php takes
// only major.minor. All three move together.
$phpFloor = '>=8.5.1';
$phpPlatform = '8.5.1';
$phpCiFloor = '8.5';

// One policy object per require-dev baseline. composer.json and composer.lock
// are separate managed files but must agree, so each pair comes from one object
// rather than from two calls that could drift apart (see ComposerPolicy).
// Modules also pin minimum-stability: the maho baseline needs the Symfony AI
// 1.0 betas, and `dev` with prefer-stable is what the modules already used.
$composerPolicy = ComposerPolicy::ensure($phpFloor, $phpPlatform);
$modulePolicy = ComposerPolicy::ensure($phpFloor, $phpPlatform, [
    'friendsofphp/php-cs-fixer' => '*',
    'mahocommerce/maho-phpstan-plugin' => '*',
    'phpstan/phpstan' => '*',
    'phpstan/phpstan-deprecation-rules' => '*',
    'phpstan/phpstan-strict-rules' => '*',
], minimumStability: 'dev', pinDev: [
    // Rector 2.9.2 and older bundle a phpdoc-parser that PHPStan 2.4 cannot
    // read, so Rector crashes on every file. Pinned, not just added, so a repo
    // that already lists rector is raised too.
    'rector/rector' => '^2.9.4',
    // Every module is developed and tested against the same Maho floor.
    'mahocommerce/maho' => '>=26.11.1',
    // Every module runs the same Pest major as maho.
    'pestphp/pest' => '^5',
    'pestphp/pest-plugin-browser' => '^5',
], allowPlugins: [
    // Pest ships a Composer plugin; a blocked plugin stops `composer install`.
    'pestphp/pest-plugin',
]);
$libraryPolicy = ComposerPolicy::ensure($phpFloor, $phpPlatform, [
    'friendsofphp/php-cs-fixer' => '*',
], pinDev: [
    // Same Rector floor as the modules, for the same PHPStan 2.4 crash.
    'rector/rector' => '^2.9.4',
    // Same Pest major as maho. Libraries have no storefront, so no browser plugin.
    'pestphp/pest' => '^5',
], allowPlugins: [
    'pestphp/pest-plugin',
]);

return [
    'owner' => 'MahoCommerce',

    // Repos the sync should never touch.
    'exclude' => [],

    // Applied to every non-archived org repo.
    'defaults' => [
        'files' => [
            '.github/FUNDING.yml' => '.github/FUNDING.yml',
            // Computed per repo: composer updates only when composer.lock is
            // committed, github-actions only when the repo has workflows.
            '.github/dependabot.yml' => Dependabot::build(...),
            // Computed per repo: align the PHP version policy with maho. Pin
            // require.php and config.platform.php to the values below, adding
            // them when absent. Skips repos with no composer.json.
            // composer.lock carries the matching content-hash and platform keys;
            // without it Composer rejects the pair and `composer validate` fails.
            'composer.json' => $composerPolicy->json(),
            'composer.lock' => $composerPolicy->lock(),
            // Computed per repo: align the PHP version the shared workflows run
            // on with maho. Only existing workflows are touched (never created).
            // Version-sensitive checks take the full matrix.
            '.github/workflows/phpstan.yml' => CiMatrix::normalize('.github/workflows/phpstan.yml', $phpCiVersions),
            '.github/workflows/syntax-php.yml' => CiMatrix::normalize('.github/workflows/syntax-php.yml', $phpCiVersions),
            '.github/workflows/install-with-prefix.yml' => CiMatrix::normalize('.github/workflows/install-with-prefix.yml', $phpCiVersions),
            // A repo's own test workflow holds both shapes: a Pest matrix and,
            // where a job needs a live backend, a single version. Normalise runs
            // first, so the matrix line is already rewritten when pin() reads the
            // file and only the scalar is left to it.
            '.github/workflows/tests.yml' => CiMatrix::align('.github/workflows/tests.yml', $phpCiVersions, $phpCiFloor),
            // lint runs once, so it takes the floor rather than a matrix. The
            // module/library groups below replace this with the verbatim shared
            // workflow, which already carries the floor.
            '.github/workflows/lint.yml' => CiMatrix::pin('.github/workflows/lint.yml', $phpCiFloor),
            // Flags AI-assisted PRs with a GenAI transparency note when the
            // `✨ ai-assisted` label (below) is applied.
            '.github/workflows/ai-assisted-note.yml' => '.github/workflows/ai-assisted-note.yml',
            // Computed per repo: tells reporters to use the repo's own private
            // advisory form, which `private_vulnerability_reporting` below keeps
            // open.
            '.github/SECURITY.md' => SecurityPolicy::build(...),
        ],
        // Issue/PR labels, keyed by name. The ai-assisted-note workflow above is
        // inert without this label, so both are synced together.
        'labels' => [
            '✨ ai-assisted' => [
                'color' => 'A371F7',
                'description' => 'Developed with the help of AI',
            ],
        ],
        // Repo settings, patched directly (GitHub has no PR flow for these).
        'settings' => [
            'allow_squash_merge' => true,
            'allow_merge_commit' => false,
            'allow_rebase_merge' => false,
            'allow_update_branch' => true,
            'has_wiki' => false,
        ],
        // GitHub Actions permissions (separate endpoint from settings). Keeps
        // CI workflows and the github-actions Dependabot updater able to run.
        'actions' => [
            'enabled' => true,
        ],
        // Security features (separate endpoints again). Enabling vulnerability
        // alerts also enables the dependency graph; the API can't do one
        // without the other (github/community discussion #180308).
        'security' => [
            'vulnerability_alerts' => true,
            'automated_security_fixes' => true,
            'private_vulnerability_reporting' => true,
        ],
        // Branch rulesets, keyed by name. GitHub Free has no organization
        // rulesets, so every repo gets its own copy. Nobody can bypass them,
        // so no workflow may force-push to or delete these branches.
        'rulesets' => [
            'Protect long-lived branches' => [
                'branches' => ['~DEFAULT_BRANCH'],
                'rules' => ['deletion', 'non_fast_forward'],
            ],
        ],
    ],

    // Files for a named subset of repos. A group's `files` merge onto the
    // defaults, so a group adds files rather than replacing the funding default.
    //
    // `repos` entries match by exact name, by glob (`maho-language-*`), or by
    // regex when slash-delimited (`/^module-(mollie|revolut)$/`).
    'groups' => [
        // Language packs are generated artifacts: maho-l10n is the single source
        // of record and pushes their entire contents (including .github/FUNDING.yml,
        // fanned out from l10n's own copy). So infra must NOT sync files into them
        // (opt them out of the default files) but still holds them to org
        // settings/security standards and makes them read-only (no issues/wiki/
        // projects/pull requests). Translations go through Crowdin, and the
        // publish workflow of maho-l10n pushes to the packs without a PR.
        'language-packs' => [
            'repos' => ['maho-language-*'],
            'files' => [
                '.github/FUNDING.yml' => false,
                '.github/dependabot.yml' => false,
                'composer.json' => false,
                'composer.lock' => false,
                '.github/workflows/phpstan.yml' => false,
                '.github/workflows/syntax-php.yml' => false,
                '.github/workflows/install-with-prefix.yml' => false,
                '.github/workflows/tests.yml' => false,
                '.github/workflows/lint.yml' => false,
                '.github/workflows/ai-assisted-note.yml' => false,
                '.github/SECURITY.md' => false,
            ],
            // No human PRs land here either, so the AI-assisted label that
            // pairs with the workflow above is pointless too.
            'labels' => [
                '✨ ai-assisted' => false,
            ],
            'settings' => [
                'has_issues' => false,
                'has_wiki' => false,
                'has_projects' => false,
                'has_pull_requests' => false,
            ],
        ],
        // The module baseline. Every module shares one cs-fixer and one rector
        // config (canonical copies of maho's, path-resilient so app-only repos
        // work), runs them from a single lint.yml that supersedes the old
        // per-tool workflows, and carries the dev tooling those configs and the
        // managed phpstan workflow need. maho keeps its own (larger) configs and
        // is intentionally not in this group. phpstan stays in its phpstan.yml.
        'php-modules' => [
            'repos' => ['module-*'],
            'files' => [
                '.github/workflows/lint.yml' => '.github/workflows/lint.yml',
                '.php-cs-fixer.php' => '.php-cs-fixer.php',
                'rector.php' => 'rector.php',
                // Dev-only files never need to ship in the Composer tarball.
                // `git archive` ignores a listed path a repo does not have, so
                // one canonical list works for every repo in the group.
                '.gitattributes' => '.gitattributes',
                '.editorconfig' => '.editorconfig',
                // Override the default PHP-only policy: modules also need the
                // lint/test tooling in require-dev (mahocommerce/maho is what
                // lets phpstan resolve the Mage_* classes a module extends).
                'composer.json' => $modulePolicy->json(),
                'composer.lock' => $modulePolicy->lock(),
            ],
            'replaces' => [
                '.github/workflows/lint.yml' => [
                    '.github/workflows/php-cs-fixer.yml',
                    '.github/workflows/rector.yml',
                ],
                // Rector discovers `rector.php` on its own, so the config moved
                // off the dotfile name. Retire the old copy in the same PR.
                'rector.php' => [
                    '.rector.php',
                ],
            ],
        ],
        // Standalone PHP packages that are not modules. They ship their own
        // dependencies and their own phpstan setup, so they take the lint half
        // of the module baseline only. Note the absence of `mahocommerce/maho`
        // in require-dev: the shared cs-fixer and rector configs use standard
        // rules only, so they do not need it, and `maho` requires
        // maho-composer-plugin, so adding it back would close a dependency
        // cycle. Rector's PHP set follows each repo's own composer.json (see
        // rector.php), which the policy below keeps aligned. maho keeps its own
        // larger configs and is deliberately not in this group.
        'php-libraries' => [
            'repos' => [
                'directory-data',
                'maho-composer-plugin',
                'maho-phpstan-plugin',
            ],
            'files' => [
                '.github/workflows/lint.yml' => '.github/workflows/lint.yml',
                '.php-cs-fixer.php' => '.php-cs-fixer.php',
                'rector.php' => 'rector.php',
                // Dev-only files never need to ship in the Composer tarball.
                // `git archive` ignores a listed path a repo does not have, so
                // one canonical list works for every repo in the group.
                '.gitattributes' => '.gitattributes',
                '.editorconfig' => '.editorconfig',
                // Override the default PHP-only policy with the two tools the
                // configs above run. Existing entries are left as-is.
                'composer.json' => $libraryPolicy->json(),
                'composer.lock' => $libraryPolicy->lock(),
            ],
            'replaces' => [
                '.github/workflows/lint.yml' => [
                    '.github/workflows/php-cs-fixer.yml',
                    '.github/workflows/rector.yml',
                ],
                // Rector discovers `rector.php` on its own, so the config moved
                // off the dotfile name. Retire the old copy in the same PR.
                'rector.php' => [
                    '.rector.php',
                ],
            ],
        ],
    ],

    // Overrides for a single repo, keyed by repo name. Merged last, so these
    // win over both defaults and groups. A `false` file source opts the repo
    // out of a default file (it still gets the default settings).
    'repos' => [
        // directory-data keeps a bespoke .gitattributes: it also export-ignores
        // its own generator scripts (generate.php, validate.php, …), which no
        // other repo has. The canonical list would drop those lines, so this
        // repo keeps its own file and takes the .editorconfig only.
        'directory-data' => [
            'files' => [
                '.gitattributes' => false,
            ],
        ],
        // Icons is a pure SVG distribution package: no PHP code, no dependencies,
        // so the composer PHP policy has nothing to police there. The PHP CI
        // matrix files don't exist in the repo, so those syncs already no-op.
        'icons' => [
            'files' => [
                'composer.json' => false,
                'composer.lock' => false,
            ],
        ],
        // The controller itself: the sync manages only its branch ruleset. It
        // holds the reusable release workflow that signs maho releases.
        'infrastructure' => [
            'only' => ['rulesets'],
        ],
        // maho also protects its maintenance branches (26.9, 26.11, ...), which
        // patch releases are cut from. maho keeps its own root SECURITY.md,
        // which also documents how to verify a signed release.
        'maho' => [
            'files' => [
                '.github/SECURITY.md' => false,
            ],
            'rulesets' => [
                'Protect long-lived branches' => [
                    'branches' => ['~DEFAULT_BRANCH', 'refs/heads/[0-9][0-9].*'],
                    'rules' => ['deletion', 'non_fast_forward'],
                ],
            ],
        ],
        // `./maho import:sample-data` downloads the branch named after the Maho
        // version (26.9, 26.11, ...), so every version branch must stay intact.
        'maho-sample-data' => [
            'rulesets' => [
                'Protect long-lived branches' => [
                    'branches' => ['~DEFAULT_BRANCH', 'refs/heads/[0-9][0-9].*'],
                    'rules' => ['deletion', 'non_fast_forward'],
                ],
            ],
        ],
        // Starter is meant to be cloned, so it must not carry our sponsor links
        // or a security policy that sends a clone's reports to us.
        'maho-starter' => [
            'files' => [
                '.github/FUNDING.yml' => false,
                '.github/SECURITY.md' => false,
            ],
        ],
        // A bot commits the SBOMs and scan results every day, so the sync
        // manages only the branch ruleset here.
        'sboms' => [
            'only' => ['rulesets'],
        ],
        // Legacy compat shim: it deliberately ships old Varien_Crypt code to
        // decrypt M1 mcrypt data under modern (libsodium) maho. The module lint
        // baseline doesn't apply (rector/cs-fixer must not modernise frozen
        // crypto code, and pulling mahocommerce/maho into require-dev breaks its
        // install), so opt out of it and keep only the PHP-only composer policy.
        'module-mcrypt-compat' => [
            'files' => [
                '.github/workflows/lint.yml' => false,
                '.php-cs-fixer.php' => false,
                'rector.php' => false,
                'composer.json' => $composerPolicy->json(),
                'composer.lock' => $composerPolicy->lock(),
            ],
        ],
        // New modules start from this template and replace its `module-NAME`
        // placeholder, so the security policy carries the placeholder too. After
        // the rename it matches what the sync builds for the new repo.
        'module-template' => [
            'files' => [
                '.github/SECURITY.md' => static fn(GitHub $gh, string $owner): string => SecurityPolicy::build($gh, $owner, 'module-NAME'),
            ],
        ],
    ],
];
