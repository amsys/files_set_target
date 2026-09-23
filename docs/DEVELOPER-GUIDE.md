# Developer guide

## Build

```sh
composer install
npm ci
npm run build        # production bundle into js/
npm run watch        # rebuild on change
```

`js/` and `vendor/` are build output. They are not in the repository. Run
`npm run build` before you enable the app. If you do not, the sidebar field
does not load. Run the build through npm, not through webpack. The webpack
config reads the package name from npm.

## Checks

Run all of these commands before a pull request. CI runs the same commands.

```sh
composer lint        # php -l over every file
composer cs:check    # nextcloud/coding-standard; composer cs:fix repairs
composer test        # PHPUnit
npm run lint         # ESLint
npm test             # node --test over tests/js/
npm run build
```

Each function in `lib/` and `src/` must have a cognitive complexity of 15 or
less. `tests/Unit/CognitiveComplexityTest.php` scores `lib/` with
`nikic/php-parser`. The rule `sonarjs/cognitive-complexity` in
`.eslintrc.json` scores `src/`. If a function goes above the limit, split the
function. Do not increase the limit.

The workflows in `.github/workflows/` are the templates from
[`nextcloud/.github`](https://github.com/nextcloud/.github). They have two
changes: the runner label is `ubuntu-latest`, and each workflow also runs on
a push to `main`. The PHP matrix comes from `<php>` in `appinfo/info.xml`.

## Layout

```
appinfo/          info.xml, routes.php
lib/AppInfo/      registers the three listeners and the notifier
lib/Controller/   the OCS endpoint for the pending target, the admin endpoint
lib/Listener/     BeforeShareCreated, ShareCreated, ShareDeleted
lib/Notification/ Notifier renders a notification, TargetNotifier sends one
lib/Service/      ShareTargetService: pending store, settings, permission check
lib/Validator/    PathValidator: the one authority on what a path may hold
src/              share-target.js (the field), admin.js, path-check.js, target-note.js
tests/Unit/       PHPUnit
tests/js/         node --test
```

## How it works

### The problem to solve

Each share has a target. The target is the path where the recipient sees the
shared file. Nextcloud computes a default target from the share folder of the
recipient and the name of the node. This app replaces that default with a
path that the sharer selects.

The sharer types the path in the sidebar, before the share exists. At that
moment the share has no id, so the browser cannot write the path to the
share. The app keeps the path on the server until the share is created. This
stored path is the **pending target**.

### The full flow

| Step | Where | What happens |
|---|---|---|
| 1 | `src/share-target.js` | The sharer types a path in the sidebar field. |
| 2 | `ShareTargetApiController` | The browser sends the path to the app. The app validates it and stores it as a pending target. |
| 3 | Nextcloud | The sharer clicks "Save share". `Manager::createShare` computes the default target and sends `BeforeShareCreatedEvent`. |
| 4 | `BeforeShareCreatedListener` | The app takes the pending target, validates it again, and calls `$share->setTarget()`. |
| 5 | Nextcloud | The share provider writes `getTarget()` to the column `file_target`. |
| 6 | `ShareCreatedListener` | The app repairs the row of each group member and sends a notification. |
| 7 | `ShareDeletedListener` | The app removes the folders that it made, after the share goes. |

Steps 1 and 2 occur while the sharer types. Steps 3 to 6 occur when the
sharer saves. The app sets the target **before** creation, so it does not
move the share after creation.

### Step 1: the field

`src/share-target.js` defines the custom element
`oca_files_set_target-share-target`. It registers the element with
`registerSidebarAction()` from `@nextcloud/sharing/ui`. Nextcloud mounts the
element in `SharingDetailsTab.vue`, below "Advanced settings". Nextcloud sets
`node` and `share` on the element as properties.

The `enabled` callback shows the field only when all of these are true:

- the initial state `user_settings` says `can_use`
- the share does not exist yet (`share.id` is empty)
- the share type is account or group
- the node has the share permission

The field sends the path 500 ms after the last keystroke, and again when the
input loses the focus. "Save share" moves the focus first, so a save always
sends the current value. A sequence counter discards an answer that arrives
after a newer request.

The timer starts again at each keystroke. Fast typing therefore sends one
request only, after the user stops. Slow typing is the costly case: a user
who types more slowly than one character each 500 ms causes one request for
each character. There is no upper limit on the interval, and the endpoint has
no rate limit. Each request does one config write.

The action also has an `onSave` callback, but this app does not use it.
`onSave` runs after the share exists, and that is too late to set the target.

### Step 2: the pending store

| Route | Body | Effect |
|---|---|---|
| `POST /ocs/v2.php/apps/files_set_target/api/v1/target` | `fileId`, `path`, `shareWith` | validate, store, return `sanitized` |
| `DELETE .../api/v1/target/{fileId}` | `shareWith` in the query | remove the pending target |

Both routes answer 403 when the caller must not set a target. Both answer 400
when `shareWith` is missing. An empty path or a bad path makes the field send
the DELETE, so the field and the stored value always agree.

The store is `OCP\Config\IUserConfig`. There is no table, no migration and no
cron job.

- user: the sharer
- key: `target.<fileId>.<first 16 hex of sha1(shareWith)>`
- value: `{path, ts}`

The key holds a hash of the recipient because `oc_preferences.configkey`
accepts 64 characters only. An account name or a group name can be longer.
The app ignores a value that is more than one hour old.

### Step 4: the listener that applies the target

`BeforeShareCreatedListener` runs for account shares and group shares only.

1. Take the pending target for the sharer, the file and the recipient. The
   read also deletes the stored value. If there is no target, do nothing.
2. Check the permission of the sharer again. Validate the path again. The
   server is the authority, and an hour can pass between step 2 and step 4.
3. For an account share with a parent folder in the path, make sure that the
   parent folder is available. Refer to "The parent folder" below.
4. Call `$share->setTarget('/' . $path)`.
5. Set the share attribute `files_set_target/target_path`, for the listeners
   that run after creation.

To stop the share, the listener calls `$event->setError($message)` **and**
`$event->stopPropagation()`. `Manager::createShare` throws an exception only
when both conditions are true. The share is not created.

The sharer does not read the message. `ShareAPIController::createShare()`
catches the exception, writes its message to the log at level `error`, and
answers `403` with the text "Failed to create share.". The sidebar shows
that text. The reason is therefore in `nextcloud.log` only, one time from
this app under the prefix `[SetTarget]` and one time from the controller.

### The parent folder

A path such as `Work/Client Files` needs the folder `Work` in the account of
the recipient. The server puts a share with an unreachable target somewhere
else, so the listener must not accept a missing parent folder.

- If `enable_auto_create_dir` is off, the parent folder must exist. If it
  does not exist, the listener stops the share.
- If `enable_auto_create_dir` is on, the listener makes the parent folder.
  It keeps the highest folder that it made in the share attribute
  `files_set_target/created_dir`.
- If a file has the name of the parent folder, the listener stops the share.

Both refusals throw `ParentFolderException`. The listener logs them at
level `warning`, because they are expected. Every other exception from the
file system, for example a read-only storage, is logged at level `error`.
In both cases the listener stops the share with the message of the
exception.

Only an account share gets a folder. A group share has one row for all
members, and the app writes no member home.

### Step 6a: group shares

The target reaches the group row, but the recipient does not see it.
Nextcloud auto-accepts the share for each member on `ShareCreatedEvent`. It
makes a `TYPE_USERGROUP` row for each member and computes the default target
again for that row. `resolveGroupShares()` then prefers that member row.

`ShareCreatedListener` therefore calls `moveShare($share, $uid)` for each
member of the group. `moveShare()` writes `getTarget()` to the member row
without a change, so the order of the two listeners does not matter.

If one member fails, the app writes a log entry and continues. The share
exists at this point, and the app can no longer stop it.

Each member row then holds the full target, also for a member whose home
does not hold the parent folder. Nextcloud repairs that row when it
registers the mount of the member: `ShareRecipientUpdater` calls
`ShareTargetValidator::verifyMountPoint()`, which finds no parent and moves
the target to the share folder of the member, under the last segment of the
target. Refer to "Known limits" for the case where this repair does not
occur.

### Step 6b: notification

`ShareCreatedListener` reads the path from the attribute `target_path` and
gives it to `TargetNotifier`. `TargetNotifier` sends a notification for
account shares only.

### Step 7: cleanup

`ShareDeletedListener` removes the folders below `created_dir` after an
account share goes. It removes a folder only when `enable_auto_remove_dir` is
on and the folder is empty. It stops at the first folder that holds
something, and it never goes above `created_dir`.

`ShareDeletedEvent` occurs after `provider->delete()`, so the share is no
longer in the listing when the listener counts the contents of the folder.

### Two copies of the rules

`lib/Validator/PathValidator.php` and `src/path-check.js` hold the same
rules. The server is the authority. The copy in the browser only saves the
user the wait. If you change a rule in one file, change it in the other file
and in both test files.

### Known limits

- The create response reports the default `file_target`. Nextcloud resets the
  target in memory after `provider->create()`. The row holds the custom
  value.
- If `provider->create()` fails after the listener made a folder, the folder
  stays.
- Two shares of the same file to the same recipient inside one hour both get
  the value that was written last.
- The location for a member who joins the group later is not verified on a
  live server.
- In Nextcloud 34 and 35, the repair of a member row can fail. The core
  `SharesUpdatedListener` validates the target for every member inside the
  create request, through one `ShareTargetValidator` instance. That
  instance keeps a `CappedMemoryCache` of "parent exists", keyed by the
  parent path only, not by the member. It reuses a cached `true` and checks
  a cached `false` again (`if ($cached)`). When a member who holds the
  parent comes first in the request, a later member without it keeps the
  full target. Their share then gives HTTP 500 until they make the parent
  folder. Observed on 34.0.4 and 35.0.0: target `Team/Board`, only the
  first member holds `Team`. When only the later member holds the parent,
  or no member holds it, each member gets the correct result. The fault is
  in Nextcloud, not in this app.
- The last request of the field and the create request of the share are
  parallel. If the create request arrives first, the listener finds no pending
  target. The share then gets the default target, with no error message. The
  path that arrives too late stays in the store for one hour. Refer to the
  `ponytail:` note in `src/share-target.js`.
- A sharer who can set a target can find out if a folder name is in the
  account of a recipient. The signal is the result of the share, not the text
  of the message. The app refuses a share when the parent folder is not
  there, and it writes no share row, so the recipient sees nothing. A generic
  message therefore removes no signal. The control is `restrict_mode`: it
  gives the permission to nobody until an admin grants it. The endpoint that
  the field uses tells the sharer nothing, because `PathValidator` reads no
  file and no account.

## Release

`appinfo/info.xml` declares the Nextcloud versions that the app supports,
from `min-version` to `max-version`. `composer.json` pins `nextcloud/ocp`
to `min-version`. The unit tests run against those stubs. Nextcloud 35 needs
PHP 8.3, so the PHP range in `info.xml` is wider than what Nextcloud 35
accepts. Nextcloud enforces its own PHP minimum.

### Next major version

Nextcloud releases a major version about every four months. The freeze has
four betas, two release candidates and the final release, one week apart.
The server milestones and the
[release schedule](https://github.com/nextcloud/server/wiki/Maintenance-and-Release-Schedule)
give the dates.

The workflow `nextcloud-next.yml` runs each Monday. It replaces the OCP stubs
with the `stable<max-version>` branch and with `master`, the next major. Then
it loads every class in `lib/` and runs the lint and the unit tests. A
scheduled failure opens the issue "Nextcloud next: canary failing". The
workflow changes no file in the repository.

For each major version:

1. Development: keep the canary green. Read the
   [critical changes](https://docs.nextcloud.com/server/latest/developer_manual/release_notes/critical_changes.html)
   each month. Watch nextcloud/server#51803 (unified sharing). It will change
   the share API and the sharing sidebar that this app uses.
2. Beta 1: run the app on the beta. Test the sidebar field, a user share and
   a group share by hand. No automatic test covers the front-end registry.
3. RC 1: raise `max-version` and publish a release. The App Store then has
   the release before the final version.
4. Final release: install the app on the final version. Raise `min-version`
   only when the oldest supported version reaches end of life.

`make dist` builds `js/` and a production `vendor/`. Then it packages
`build/artifacts/files_set_target.tar.gz`. The file list comes from
`git ls-files`, so no untracked file reaches the tarball. `make appstore`
packages only what is built, and it refuses a `vendor/` that holds dev
packages.

The workflow `appstore-build-publish.yml` publishes the app. Keep `<version>`
in `info.xml` and in `package.json` the same. Tag `vX.Y.Z` with the same
value, publish a GitHub release, and the workflow builds, signs and uploads.
The workflow needs:

- a signing certificate for the app id, from a pull request on
  [`nextcloud/app-certificate-requests`](https://github.com/nextcloud/app-certificate-requests)
- the repository secret `APP_PRIVATE_KEY`, the key of that certificate
- the repository secret `APPSTORE_TOKEN`, from the apps.nextcloud.com account

All three are available. The certificate is merged upstream, and both secrets
are set on the repository.

The app id must also be registered on apps.nextcloud.com. A merged
certificate does not register the id. Registration is one call, made one
time, and it is done for `files_set_target`. If the id is unknown, the store
answers a release upload with `HTTP 400` and the body `App <id> does not
exist, you need to register it first`. The workflow hides this answer,
because it uses `curl -f`. The proof of ownership is the app id, signed with
the key of the certificate:

```bash
SIG=$(printf '%s' files_set_target \
  | openssl dgst -sha512 -sign files_set_target.key | openssl base64 | tr -d '\n')
```

Send `{"certificate": "<the .crt>", "signature": "$SIG"}` to
`https://apps.nextcloud.com/api/v1/apps` with the header
`Authorization: Token <APPSTORE_TOKEN>`. The store answers `HTTP 201`.

To make a release:

```bash
gh release create vX.Y.Z --title "X.Y.Z" --notes "<notes>"
```

The workflow stops if the tag is not `v` plus the `<version>` in `info.xml`.
It signs with the certificate that it downloads from
`app-certificate-requests`. Therefore the secret `APP_PRIVATE_KEY` must be
the key of that certificate.

Keep the local copy of the key and the certificate in the repository
folder, for the registration call above. `.gitignore` excludes `*.key` and
`*.crt`, and `make dist` packages `git ls-files` only, so neither file
reaches a commit or a tarball.
