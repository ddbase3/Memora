# CRM settings

The existing ClientStack Settings display discovers the Memora-owned
`CrmSettingsTab` (CRM, order 85) and its first child
`CrmentriesSettingsTab` (Entries, order 10). The child is an ordinary
feature declaration with the same default administration audience as the
other protected configuration views. A hidden or denied feature cannot be
invoked directly through the display. No native entry grants are created
or changed by installing the tab.

## Entry management

The shared ModularGrid and ModularDialog provide the normal Settings grid
and dialog lifecycle. A page contains 50 readable content entries, with a
native total. The list uses `IEntityDataService::getEntriesPage()`. The
native active profile still constrains the selection, including its
archive override. The search uses Memora's existing indexed special
search (including phonetic matching; it is not a literal scan of all
cells). Archive, type, exact system tag and module ID filters combine in
the native query. Column sorting supports name, ID, archive flag, type
alias, localized type label, connection count, creation/change time and
delete lock. Native names use language ID 1, matching the existing
`setname` mutation; type labels are localized by Memora. The ID is the
native final ordering tie-breaker. Native reference placeholders are
not CRM content.

The details view is fetched on opening, shows the native list fields,
safe typed payload through the existing bounded read interface, and the
native activity summary. Fullscreen is owned by ClientStack's
RowDetailPlugin. All data is inserted as text.

The dialog editor uses the intersection of the native read and write
field catalogs; identities, protected or storage-managed fields and JSON
objects are not editable here. It supports non-protected scalar fields,
including nullable values, and the native name. Creation uses native
registered content types. File entities cannot be created or duplicated
through this generic editor: the file-specific service and its byte
payload would be required. File deletion, however, uses the existing
IEntityFileService so the physical file is not orphaned.

Duplicating an entry opens a new editor populated with the displayed,
writable scalar fields. On confirmation, the native create service
assigns a new identity and existing owner grant. It does not copy
relationships, system tags, grants, metadata, comments, files, audit
history or protected/JSON data. The source remains unchanged. This is
not an exact deep clone.

Relations display the first 50 readable content peers and the native
total. The operator adds a peer by native ID and may remove a displayed
relationship. The server requires source edit and peer view before
using the existing native relation mutation. Other peers remain
unchanged. Comments show the latest 100 with native author/date and the
total; adding a comment calls the existing activity API. Native comment
edit/delete or reply administration is not included in this first tab.

The row menu offers edit, duplicate, relations, comments,
archive/unarchive, delete and clipboard copy as applicable. Deletion
requires a confirmation. Bulk archive/unarchive is atomic via the
existing native entry transaction (up to 100 selected, loaded, editable
records); all IDs are checked before the first mutation. The server
rechecks feature and resource permissions for every action. Delete
locks and the current native edit decision remain authoritative.

Selection follows the shared SelectionPlugin across pages and filters.
The shared RecordExport discovers installed JSON and CSV report
exporters (provided by Vizion in XRM). Export supports selected,
currently filtered, and all profile-visible records. Selected exact-ID
requests intentionally use the native explicit-entry lookup semantics,
independent of current grid filters and active UI profile, but never
without native access. Export includes only explicitly selectable grid
identity/list fields, not complete typed payloads, comments, credentials,
file bytes or ACLs. Clipboard copy uses the same server export, including
cross-page selection; requires a secure browser context. Maximum 1,000
records and 5 MiB. Missing/withdrawn selected entries cause rejection,
not a partial download. Export batches are bounded; filter/all export
is not a historical snapshot under concurrent edits.

## Composition and installation

This is a Memora plugin UI contribution. It does not modify XRM project
settings, ClientStack, native entity service bindings or the schema.
The manifest explicitly requires the current UiFoundation and ClientStack
versions from the supplied XRM because their settings, export, detail
fullscreen and selection contracts are used. Existing XRM composition
already registers the `base3` feature and explicit `xrm` entry
authorities and the ResourceFoundation native service aliases. No new
permission grant, migration, database configuration or service binding
is necessary. If a host does not compose these authorities correctly,
the feature/operations fail closed. JSON/CSV are offered when the
corresponding existing report exporters are installed.

Apply the ZIP at the XRM root, then use the normal BASE3 classmap
regeneration if discovery caching is enabled. Verify the Memora
feature in the existing authorization administration; use the existing
administration audience rather than assigning new broad native entry
rights. Other Settings groups remain unchanged.

## Verification

Run the repository's existing PHP lint and PHPUnit harness for
`test/Display/CrmEntriesDisplayTest.php`. It checks the native page
contract, invalid origins and sort fields, feature denial, withdrawn
resource rights, safe create fields, bulk prechecks, file deletion and
the related-peer boundary. Also run the existing native integration checks:

```sh
php plugin/MissionBayXrm/test/Integration/NativeEntryPageSmoke.php
php plugin/MissionBayXrm/test/Integration/XrmReadSmoke.php
php plugin/Memora/test/Search/SearchQueryCompilerSmoke.php
python3 plugin/Memora/test/Display/CrmEntriesBrowserTest.py
```

The Python test uses Playwright, PHP CLI, the actual Memora template,
the actual ClientStack TabControl template, the existing LLM reference
fixture in KeyHarbor, and production grid/dialog assets, with synthetic
JSON endpoint data. Run with `CHROMIUM_BIN` if Chromium is installed
elsewhere. Ten rounds alternate German/English, viewport width, grid
asset/source, and initial server/AJAX loading. Component-only mode is
only for isolated JavaScript smoke testing, not host acceptance.

For release, additionally exercise real CRM data in XRM: compare
Provider > LLMs and Agents > Agents layout, search/combined filters,
both sort directions and incremental loading, keyboard row expansion
and fullscreen exit, column controls, dialog focus, save/duplicate,
relationships/comments, confirmed delete, selection across reload,
CSV/JSON/clipboard, bulk rollback, zero-result/failure states and
authorization withdrawal. Confirm the settings tab disappears and direct
URLs deny when the feature is revoked. Confirm native record visibility
and grants are unchanged. Test mutations on disposable records only.
The development environment lacked the PHP executable and functioning
Chromium binary; consequently PHP and browser test results, runtime
discovery, live DB behavior and accessibility acceptance are not
established by this patch.
