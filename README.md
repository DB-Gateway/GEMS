# Gateway Property systems portal

The Gateway Property portal serves its six nested Laravel modules through one development server on port `8004`. All modules read the single `.env` in this project root. Dealer Concern uses the `GDC_` settings; GLPS uses `GLPS_`. Every system keeps its routes, dependencies, storage, database and encryption key.

**Gateway Property** is the portal brand. The signed-in landing page has centered system cards and an account dropdown for Connect accounts, Switch account, and Sign out. Its title types the supplied Gateway logo and trademark, then `PROPERTY` in the bundled Eurostile Extended Black font at the same letter height. The CSS loop holds the full name and erases both words in reverse, with a cursor moving between words even when the title wraps on mobile. The original PNG is preserved at `public/images/gateway-wordmark.png`; `public/images/gateway-wordmark-with-trademark.svg` embeds it with a clearer trademark beside Y. Fixed word widths and measured reveal boundaries keep the layout steady. Each web system has a **Back to Module** link in its sidebar. Return links preserve the current host and parent path when served through the portal; standalone systems use the portal's root `APP_URL` (or optional `GETMS_PORTAL_URL`) through `bootstrap/system-hub.php`.

| Card | Module path | Environment prefix |
| --- | --- | --- |
| Property Management System | `/modules/PMS/public` | `PMS_` |
| NVPDI | `/modules/GW-NVPDI/public` | `NVPDI_` |
| GAC | `/modules/GAC-systems/public` | `GAC_` |
| IT Asset | `/modules/IT-Asset/public` | `IT_ASSET_` |
| Dealer Concern | `/modules/GW-GDC/public` | `GDC_` |
| Gateway LTO Processing System (GLPS) | `/modules/GLPS/public` | `GLPS_` |

## Portal login and account access

Gateway Property has its own MariaDB database, `gateway_module_users`. Its central `users` table stores portal usernames, passwords, active status and canonical `user_type`; `portal_module_accounts` stores the exact native user ID used for each permitted web system. Native credentials remain unchanged. Every launch reloads the mapped native row, checks that it is active and still has the expected native role, and then issues the existing one-use handoff ticket.

The seeded management usernames are `Gateway.ADMIN`, `Gateway.ITMANAGER`, `Gateway.GM`, `Gateway.GRM`, `Gateway.BOM`, `Gateway.PMMANAGER` and `Gateway.DIALA`. Department support, dealer and regional technician users are provisioned individually from their existing native module accounts by `php artisan portal:import-scoped-users`. Add `--dry-run` to inspect the plan or `--export=docs/portal-scoped-users.csv` to export the account list without passwords. Their initial password is `GETMS_BOOTSTRAP_PASSWORD`; new scoped accounts must change it on first sign-in. Subsequent imports preserve passwords and administrator-managed assignments. Department Head System Admin is consolidated into ADMIN and the duplicate `Gateway.DEPTHEAD` seed account is removed. The old generic support/dealer/technician examples are deactivated after the scoped users are created.

Where a module has the same canonical role, the mapping uses that role. Some modules do not define GM, GRM, BOM, department-head or IT-manager roles, so their central management accounts use the explicitly stored native administrator-equivalent mapping created during provisioning. The mapping table makes that choice stable and reviewable even when several native users share a role.

The login has no system dropdown. A central account goes directly to its assigned system grid. Existing native module credentials remain supported for compatibility; when one identifier verifies against several native databases, Gateway Property asks which verified system account to use. The selected or central account determines the displayed name, role and permitted cards. Account roles/status are reloaded on every portal request, and changed passwords invalidate the portal session.

Each web module now accepts a 60-second, single-use Gateway Property handoff for the exact native account ID verified during portal sign-in. The native module checks its current password hash and active status, creates its own session, and follows its existing password-change flow. The six modules have no local login forms or logout controls: their legacy web login and logout URLs return to Gateway Property, and **Back to Module** preserves the signed-in session. Sign in and switch accounts through the main portal. Mobile API authentication remains separate. Account pairs with different usernames/passwords can be verified and linked once from Gateway Property **Connect accounts**; only an account whose existing credentials verify can be linked. The link stores source IDs and password-hash fingerprints in `storage/app/portal-links`, with no password or changed credentials. If either account's password changes or is disabled, the link stops working until reverified. Allowed cards without a verified or linked native account are shown as unavailable; they do not impersonate a similarly named account. The one-time handoff tickets live outside the public directory in `storage/app/portal-handoff`.

Access is defined in `app/Services/PortalAccess.php`. Administrators can assign any of the six web systems to any central portal user, regardless of portal role. The central workspace and direct launches require a valid native account assignment (or the existing ADMIN fallback); changing a portal role preserves assigned module access. Unassigned systems remain unavailable. Portal administration still requires the central ADMIN role. Each assigned account's native role, status, and scope continue to control its module permissions, and native module sign-ins retain their existing role rules. Central accounts receive web cards only; native mobile access remains unchanged. See `docs/portal-user-management.md` for the scoped user import and administration workflow.

Portal sessions and login throttling use separate file storage by default (`PORTAL_SESSION_DRIVER`, `PORTAL_SESSION_COOKIE`, `PORTAL_CACHE_STORE`), so module session cookies remain independent. Root migrations create the central users, mapping, queue and support tables in `gateway_module_users`.

The portal and all six module test suites force SQLite `:memory:` settings, including their module-prefixed database settings. Their shared test base in `bootstrap/isolated-database-test-case.php` also rejects a resolved non-memory database connection before test migrations can run.

## Android mobile cards

GAC Mobile and PDI Mobile open protected Android download pages. APKs live outside `public` at `storage/app/mobile/gac-mobile.apk` and `pdi-mobile.apk`; matching `.json` metadata records the API URL, build time and SHA-256. Downloads require an active portal account with that mobile permission. Optional `GAC_MOBILE_APP_URL` / `NVPDI_MOBILE_APP_URL` values can point the cards to another launch/install page.

On an Android phone, install the app and select **Open installed app** from its Gateway Property page. Gateway Property issues a single-use, 180-second ticket for the verified or connected native GAC/PDI account and launches the matching Android package. The app exchanges that ticket for its normal API token and opens the user's native dashboard without a second password entry. Mobile tickets are separate from web-module tickets. A mobile card without a matching native account stays unavailable until the account is connected in Gateway Property. PDI Mobile itself only supports pickup personnel and security roles; other native PDI roles cannot launch that app, while their web PDI access remains governed by the portal role rules.

These builds use the PC's current Wi-Fi address `10.0.20.100` and port `8004`. Keep Gateway Property running with `php artisan serve --host=0.0.0.0 --port=8004` and connect the phone to the same network. If the PC address changes, rebuild with the new reachable host and replace the protected APK/metadata:

```powershell
# From ../GAC
C:/src/flutter/bin/flutter.bat build apk --release --dart-define=GAC_API_URL=http://10.0.20.100:8004/modules/GAC-systems/public/api
# From ../NVPDI-MOBILE
C:/src/flutter/bin/flutter.bat build apk --release --dart-define=NVPDIS_API_BASE_URL=http://10.0.20.100:8004/modules/GW-NVPDI/public/api
```

The mobile projects retain their existing development signing configuration. The account connection step, when needed, verifies the existing system credentials once and never changes them.

## Local setup

1. Copy `.env.example` to `.env` in this project root if `.env` does not exist. `APP_URL` belongs to the portal; each module's prefixed `APP_URL` includes its module path on that same server.
2. Install PHP dependencies with `composer install` in the root and each module directory. Module Composer setup uses `scripts/ensure-module-environment.php` to create missing keys in the root `.env` while preserving existing keys.
3. For a fresh installation, generate the portal `APP_KEY` from the project root with `php artisan key:generate` if it is empty. Initialize a missing module key with `php scripts/ensure-module-environment.php NVPDI` (or `GAC`, `IT_ASSET`, `GDC`, `GLPS`) from the root. The GDC and GLPS setup commands import missing prefixed settings from their module `.env` files, preserving existing encryption keys and database credentials. The local file is retained as a migration reference; runtime settings come from the root `.env`. PMS uses the portal key. Keep existing keys when moving an installation.
4. Start MySQL, create `gateway_module_users`, and set `DB_DATABASE=gateway_module_users`. Keep `PMS_DB_DATABASE=gateway_pms` and the other module-prefixed database settings so every module retains its existing database. Set `GETMS_BOOTSTRAP_PASSWORD`, then run `php artisan migrate --force` and `php artisan db:seed --force` from this project root. Run module migrations from their own directories only when those databases need an update.
5. Start the server with `php artisan serve --port=8004` from the project root. Open `http://127.0.0.1:8004` and select a module card. The root `server.php` routes each module's pages, assets, and public storage through port `8004`, including GLPS. No separate GLPS server is needed.

If you serve through Apache or another host, update `APP_URL` and each module's prefixed `APP_URL` to their actual addresses, then run `php artisan config:clear` in the root and each affected module directory. The modules' README files contain their database and account details.

## NVPDI mobile API

NVPDI's API is served by the same root server at `/modules/GW-NVPDI/public/api`. The root `.env` sets `SERVER_HOST=0.0.0.0` so a phone on the same network can reach port `8004`. Start it from this directory with `php artisan serve --host=0.0.0.0 --port=8004`.

The Android emulator uses `http://10.0.2.2:8004/modules/GW-NVPDI/public/api`. A browser or desktop on this PC uses `http://127.0.0.1:8004/modules/GW-NVPDI/public/api`. For a physical phone, use this PC's Wi-Fi IPv4 address instead of loopback, with both devices on the same network. The Flutter project supports this with the `NVPDIS_API_BASE_URL` build flag; its README contains the run commands. Check connectivity with `<API_BASE_URL>/health`.

GLPS retains its own database, uploaded documents and permissions. Existing native GLPS credentials can sign in to the portal. GLPS `ITAdmin` resolves to portal `ADMIN`; `Dealers` resolves to `DEALER`; legacy `LTO Manager` resolves to `LTO SUPERVISOR`. An administrator assigns each central GM, dealer or LTO user their exact existing GLPS account in User Management. GLPS dealer accounts are never assigned automatically by name or by selecting the first dealer. Run `php artisan db:seed --class=PortalModuleAccountSeeder` only when management bootstrap mappings are needed; existing administrator-selected mappings are preserved.
