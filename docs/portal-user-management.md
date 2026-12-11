# Portal user management

Sign in with the central **ADMINISTRATOR** account (Gateway.ADMIN) and open **User Management** from the profile dropdown. GM, GRM, BOM, IT managers, and native module administrators cannot manage central portal users or their assignments. Department Head System Admin is no longer a separate portal role: legacy native role names resolve to ADMIN. The redundant seeded Gateway.DEPTHEAD account is consolidated into Gateway.ADMIN by migration 000008; other existing central department-head administrator accounts become ADMIN with their credentials preserved.

## Assign visible modules

1. The **Database** label and summary cards appear as soon as User Management opens. Select **Total users**, **Active accounts**, **Inactive accounts**, or **Password changes** to load that group, or use **Load users** / **Search users**. Confirm your administrator password to read individual records. Search by name, username, email, or scope within the selected group. Cards start a fresh group search; account totals always cover the full directory.
2. Select a user's name, row, or **Manage** and enter your administrator password in the modal to open their details. Account details and password controls appear side by side on larger screens, followed by a grid of module account cards. The table shows 10 users per page. **Previous** and **Next** appear above and below the table, preserve its filter and search, and jump immediately to the results after confirmation.
3. Under **Module account assignments**, choose an active existing account for any of the six web systems, regardless of the user's portal role, then confirm each assignment with your administrator password.
4. Remove an assignment with another password confirmation to hide its card and block direct launches immediately, including in existing portal sessions.

The directory shows account totals, active and inactive counts, and required password changes before loading individual records. Each module card shows its assigned account and scope, with a status of **Assigned**, **Not assigned**, or **Needs review**. The assignment summary counts connections with a currently valid native account and matching native role.

Administrators can assign any web system to any central portal user. The user's workspace and direct launches follow these valid native account assignments, independent of portal role. Changing the portal role preserves assigned system access; the portal administrator role still controls access to User Management. The administrator's existing native-account fallback remains available. Other users need an explicit assignment; their role alone does not provision an account. The selected native account's role controls permissions inside that module, so select an account appropriate for that person. Accounts must first be provisioned inside their respective modules. Assign each GLPS user their exact native account; its region, brand and branch appear as the scope label. Dealers receive no automatic GLPS assignment. Native GLPS permissions and branch restrictions remain enforced after launch.

| Portal role | Systems available for administrator assignment |
| --- | --- |
| All roles, including USER | PMS, PDI, GAC, IT Inventory, Dealer Concern, GLPS |

Central accounts receive assigned web cards only; existing native role permissions and mobile access remain unchanged. Existing native aliases such as `5S_SERVICE`, `sales_manager`, and `pickup_personnel` are normalized to their canonical roles. GLPS `ITAdmin` resolves to `ADMIN`, `Dealers` to `DEALER`, and legacy `LTO Manager` to `LTO SUPERVISOR`. LTO Staff and LTO Admin remain distinct roles.

Assignments control central portal cards and launches. PDI currently has no web dashboard configured for native Security OIC or Security Guard accounts; their existing workflows are in its mobile app. Granting PDI access in the portal does not add those module screens.

Assignments stop working when their native account is inactive, deleted, unavailable, or its role no longer matches the assigned role. Native module sign-ins show only their own permitted web module and existing mobile app. Selecting or verifying other accounts during sign-in does not grant extra cards to the selected identity.

There is no module access requisition, approval queue, request form, or self-service account connection workflow. The removed URLs return 404. Existing central mappings are retained. Migration 2026_10_14_000007_remove_module_access_requests.php preserves any previously approved central connections as administrator assignments before removing the obsolete request table. Audit history remains in portal_admin_audits.

## Users and passwords

### Department, dealer, and technician accounts

`php artisan portal:import-scoped-users --dry-run` inspects the native databases without changing accounts. Run `php artisan portal:import-scoped-users --export=docs/portal-scoped-users.csv` to create the scoped portal users and export their usernames and assignments without passwords. Normal database seeding also provisions these users.

Each active Department Support account (including IT Support) receives `Gateway.DEPTSUPPORT.<department code>` and its exact Dealer Concern account. Each active PMS dealer receives `Gateway.DEALER.<PMS username>` with the exact PMS account and the uniquely matched Dealer Concern primary branch account. The importer matches normalized branch names, then a unique full street address for renamed sites. It never merges accounts based on a person's name. Multiple PMS users at the same dealership remain separate portal users. Unmatched or ambiguous dealers receive only their verified native system, with a warning, and unmatched Dealer Concern accounts receive a separate `Gateway.DEALER.GDC.<native ID>` user.

Regional technicians receive `Gateway.TECHNICIAN.NCR`, `Gateway.TECHNICIAN.VISAYAS`, and `Gateway.TECHNICIAN.MINDANAO`, linked to their exact IT Inventory accounts. If a department or region has multiple users, their native IDs distinguish their usernames.

The department, primary dealer area/branch, or technician region appears in the profile and User Management. Dealer Concern's assigned-branch lists, PMS dealer associations, and IT Inventory's regional restrictions remain in their native databases and are enforced by the native account used for handoff. Portal scope labels describe those accounts; they do not replace native permission checks. The current Omoda Jaecoo/Kodak Bldg pair is matched by the same full Chino Roces street address.

New accounts use `GETMS_BOOTSTRAP_PASSWORD` and must change it on first sign-in. Repeated imports preserve passwords, administrator edits, disabled accounts, and removed or changed assignments. The old generic Gateway.DEPTSUPPORT, Gateway.DEALER, and Gateway.TECHNICIAN examples are deactivated after their real scoped users are provisioned. Native accounts, credentials, department assignments, branches, and regions are never rewritten by the import.

Create, read, edit, and delete central portal users with administrator password confirmation for every action. You cannot delete, disable, or demote your own administrator account.

Administrator password confirmation appears in a modal for each action, including password changes and module assignments. Password errors remain inside the modal, and Cancel or Escape dismisses it without performing the action. A successful modal verification does not unlock other actions: the server also authenticates the actual submitted action. Password fields are cleared when the modal closes.

**Generate password** fills both creation fields with a random 20-character temporary password containing uppercase, lowercase, digits, and symbols. Select **Show password** to copy it for the user before saving. Passwords are not stored in browser storage or flashed into the server session.

Use **Change user password** to reset an existing user's password. New users and users receiving an administrator reset must change their temporary password in a modal before accessing their workspace. The server blocks module launches and administration actions until this change succeeds. The user can still sign out. Changing your own administrator password signs you out to sign in again.

Existing accounts keep their current passwords. Successful password changes rotate sessions and invalidate older sessions. Passwords must be at least 12 characters and at most 72 bytes. Five failed password confirmations trigger a temporary limit.

## Setup and storage

Central assignments are stored in portal_module_accounts. Administration reads and successful changes are audited without storing passwords. User edits, deletions, password resets, and assignments require a version from a confirmed read.

Run `php artisan migrate --force` from the portal root before importing users. The bootstrap module seeder provisions mappings for central ADMIN and ITMANAGER accounts. It preserves existing administrator assignments and repairs invalid IT-manager bootstrap mappings marked `exact` or `fallback` using an active native account with the expected role. Run `php artisan db:seed --class=PortalModuleAccountSeeder` to apply that repair without resetting passwords. Administrator-selected and scoped user mappings are preserved. The scoped user importer provisions the department, dealer, and technician users described above; other portal users receive their modules through User Management.
