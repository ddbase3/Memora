# Authorization changes in Memora

The 2026-10-19 authorization migration uses the BASE3 authority contracts and
existing native XRM user, group, role, permission and entry-ACL sources. The
plugin introduces no extra ACL storage. If active, the Manager/server RPC layer
processes authenticated user identifiers and grant metadata over the configured
XRM microservice connection. Entry ACL changes use the existing Memora entity
update transaction and are subject to native edit permissions. Native role and
permission catalog changes are restricted to the XRM `system/admin` decision.

Revocation or replacement affects active native grant or role relation rows,
not archived deployment backups or external logs. Exact data retention, audit
policies, host-only storage, network recipients and subject-rights workflows
cannot be established from the uploaded selective sources and must be verified
against the live project. This module document is not a privacy notice or a
claim of regulatory compliance. See the host root `PRIVACY.md` and
`docs/authorization-xrm-manager.md` for operator responsibilities.


## Host-provided service group identities (2026-10-25)

`IMemoraRoleResolver` may now be overridden in project composition through its
existing DI slot. The XRM host supplies only operator-configured existing
group IDs for HMAC-verified technical principals. Memora remains the authoritative
entry ACL evaluator and does not store a copy of service membership or new
personal data. Service membership mappings are stored outside this plugin in
host configuration; KeyHarbor processes credential metadata separately. The
operator retains responsibility for deletion and revocation of memberships,
backups and historic ACL changes. No additional network recipient is created.


## DataHawk schema reporting integration (2026-11-16)

Memora exposes its existing local JSON table/field metadata through the already installed DataHawk schema-definition registry under technical scope `memora`. No new schema copies, database rows, account records, or network recipients are created by this registration. The metadata can contain internal table names, field descriptions, joins and sensitivity indicators. Access to the interactive DBDesigner is governed by Vizion's existing feature authorization and the host's configured grants; this change neither grants new permissions nor publishes entry contents. Operators remain responsible for restricting access and for deployment-specific logging, backups and retention.


## SQL search index (5.1.0)

The Memora worker reads stored entry names and textual payload fields, and writes derived phonetic codes with the native entry and language IDs to the existing local `base3system_syssearch` table. These derived data can still disclose information about persons and must be protected like the source data. Account credential fields, fields named like passwords, secrets, tokens or private keys, and binary file content are excluded by the indexer. Existing records may contain sensitive data in other text fields; operators must evaluate their actual data model and applicable retention requirements. No external recipient is added and no embedding request is made. Entry deletion removes derived rows on the next successful cleanup; modification replaces the old rows. Existing native access filtering controls result entries and linked tags. Direct database access, exports and backups must be restricted accordingly. The worker state stores processing timestamps and IDs in the existing state store; operational logs use technical error codes, not indexed text. Retention and deletion of backups remain deployment responsibilities. Existing historical index contents must be rebuilt, not kept as a second active index. Live authorization, database and accessibility verification remain deployment checks.


### SQL search collation correction (5.1.1)

The existing literal substring predicates normalize both operands to the same character set and collation during query execution. This does not change stored source or derived data, retention, state, authorization, logging or recipients. The same existing search terms and text fields are processed in the database; no additional data is collected or transferred.

The internal inventory reader processes native entry identity, data, archive status and direct user/group grant records for authorized background index maintenance. Native reference placeholders (`type_id = 1`) have no local content and are excluded from content snapshots, but their UUIDs remain available as relation metadata. No native references are deleted. It is not exposed through interactive query options and does not change the native authorization model. The existing direct grant reader is shared with the inventory snapshot. Native query failures are exceptions rather than empty data results; the Memora adapter does not expose SQL diagnostic values in the exception. No additional native storage, recipients or retention policy is introduced by these internal read operations. The consuming embedding plugin owns its external processing and retention.

## Entry change notifications

Memora emits a post-commit event with the operation and native entry IDs (including relation peers). IDs can identify records relating to people. The shared in-process event manager dispatches to installed listeners; Memora itself adds no event table, retention policy, external recipient or embedding request. Native authorization and existing mutation services remain the owners of entry and grant writes. The notification does not contain text, tags, grant values or credentials. Notification errors are logged with the operation/exception class, not entry content. A failed notification or peer-discovery read does not roll back a successful native write; the consuming index's regular reconciliation remains necessary. Listener-owned persistence and deletion are documented by those plugins.

The internal inventory reader can restrict its existing native query by selected type aliases before pagination. This reduces unnecessary reads of excluded entries. No ACL bypass is added to interactive queries, and no new storage, recipient, log or retention policy is introduced.

## Native bounded entry reads

The actor-scoped read API processes existing content, structural tags, modules, metadata, relationships, time values and native access grants for live searches, counts and aggregates. The existing query pipeline and authorization rules apply before selecting results and at every relationship hop. Counts and negative conditions concern readable entries only. These calls intentionally do not use the UI profile or the trusted inventory bypass. Known credential fields/keys and technical file paths are excluded from the bounded projection, including recognized nested JSON keys; arbitrary free text or unknown keys may still contain secrets or personal data. Catalog definitions are structural; entry-derived counts and keys use the readable selection. File content is opt-in and size-bounded by the consuming agent resource, using existing storage and permissions. Existing comment/activity data may identify authors. No new persistence, external recipient or retention is introduced inside Memora. Consumers must document any transfer, logging and retention of returned data.

Exact field projections on the bounded read API select requested payload columns and metadata keys through the existing native load extensions. The three native identity fields remain present. Unselected payload columns/keys are not loaded for a partial section, and omitted result fields are not sent to the consumer. Whole-section requests and legacy native reads remain supported. Identifier comparison normalization does not change stored data, grants, retention or recipients. This is data selection, not pseudonymization; selected values can still identify people. Existing consumer logging and access obligations remain unchanged.

## Native write scopes and restoration

Native entry mutations process existing content, structural tags, relationships, metadata, comments, native identities, direct grants, personal entry data and file bytes within the existing database and file storage. Write transactions and rollback observers keep temporary preparation and prior file contents in process memory until completion. No new persistent backup store or external recipient is introduced. Existing deletion, retention, access and author/actor rules remain applicable. Native comment writes require entry edit permission and authorship comes from the current verified identity; the agent resource restricts personal entry data writes to that identity and requires readable entries. Notifications contain native entry identifiers after successful commit and do not supply write permission. Rollback of normal errors is distinct from recovery after crashes, uncertain database commits or storage restoration failures. Existing logs, backups and previously transferred data are not removed automatically.

## Native structure administration

The optional authorized structure administration capability processes existing scope, module, system tag and type definitions, localized descriptions, assignments, current verified actor identity and native administrative authorization decisions. Impact calculation reads global native membership identities, including archived/private entries, in bounded pages inside the existing transaction, but returns only aggregate counts, native structure identifiers and definition data. Internal membership identities contribute to an in-process fingerprint; no list of private entry identities or payloads is returned. Usage-only tag diagnosis does not expose hidden-only tag names. Structural descriptions and identifiers can nevertheless contain personal or confidential information. The ordinary entry-read boundary and native ACL are unchanged. No new native persistence, audit store, processor, credential, recipient or retention interval is added. Native shared/exclusive locking reads use the existing database connection. Structure changes do not modify entry contents or automatically remove previously retained data. Existing consumer retention, deletion, backup, access verification and external processing obligations remain applicable.

## Native account privacy operations (5.1.2)

The existing Memora DataHawk service reads the native XRM user row
(`base3system_sysuser`) for scoped account information, access, portability
and correction. It never exports the password field. The expressly approved
account anonymization operation updates one row in place: name and fullname
become `anon-<native-id>`, email becomes empty, password is replaced by a
non-authenticating value and native mode is set to 3 (retired). Native ID,
language, roles, groups, comments, activities, ACLs, user-data, profiles,
files and all other XRM records remain. No XRM row is deleted by this
operation. A transaction locks and rechecks the affected account; failed
verification aborts the transaction. Repeating the operation on the same
verified retired row is safe. The reserved ID 1 cannot be changed.

The alias and surviving links are pseudonymous, not proof of irreversible
anonymity of all XRM processing. Existing backups, historical content and
personal data in other tables or modules remain and require separate review.
No new recipients, tables, storage paths or configuration are introduced.
Account login reuse through existing login-key integrations must be avoided;
technical service principals remain separate. Existing XRM sessions must
authenticate again after deployment because the session is now bound to the
native ID. In-flight work is not terminated by this change.

### Verification of scoped account completion

The transaction verifies the fixed invalidation marker using an account-ID
predicate without selecting or exporting the password field. For a previously
retired account, it verifies the same row and marker without performing an
additional write. COMPLETE certifies only the native row transformation.
Historical content, related rows, technical service identities and backups
are unaffected; no irreversible full-person anonymization is claimed.

## Search index connection scope

The existing search-index advisory lock is tied to one physical connection. Connection loss aborts the batch without replaying application statements. Search data, cursor storage, permissions, retention and recipients remain unchanged.


## Existing allocation identities (5.1.3)

A native allocation addition checks existing source/peer IDs in the current
write transaction to avoid duplicating a relation when legacy rows are
stored in reverse ID order. Existing allocation row IDs and associated
data are preserved by repeated additions. Explicit removals and replacement
retain their existing behavior. Pre-existing duplicate or self rows are
not silently deleted or merged, and the obsolete connections counter is
not recalculated. Native edit checks, existing audit and event behavior,
stored data, recipients, retention and deletion policies are otherwise
unchanged. No migration, new store or processing recipient is introduced.

## Native entity pages (5.1.4)

Existing authorization and profile predicates determine both the page and
its distinct total. The requested type names are loaded from existing
native descriptions for the authenticated actor's language and the native
default language. Counts, labels, and peer identities remain resource
data; do not make a failed or incomplete query appear as a successful
empty result. No extra storage, grant, recipient, audit stream, transfer,
or retention change. No historical allocations or connection counters
are updated by these reads. Live access withdrawal, database isolation
and performance remain deployment verification responsibilities.

## Native activity read protection (5.1.5)

Entity logs and comments may contain user identifiers, activity timestamps,
actions and user-authored text. The existing native XRM entry/view decision
now gates both activity reads in Memora before processing their associated
rows. Denied and indeterminate decisions do not read these tables; access
is evaluated again on subsequent calls. Existing authorized readers,
storage, transport, recipients, mutation rules and retention remain
unchanged. No new grants, personal data or disclosure destination are
introduced. This does not alter historical logs, establish their accuracy,
or prove deletion or retention compliance. The existing addLog operation
and independent logging systems are not changed by this read-protection
step. Review production access and retention in the actual deployment.

## Activity author display name

A permitted activity read can additionally return the current stored
author fullname for the entry's log and comment rows. No login, email,
credential, or unrelated account data is projected. A missing author
record leaves the name null and does not delete or hide the historical row.
A changed account name is not an immutable historical name snapshot.
The existing entry access decision is applied before the same query;
no additional recipient, database field, retention, or deletion process
is introduced. Verify actual actor permissions and data minimization
on the deployed XRM transport.

## Bounded native activity summary (5.1.7)

The existing native entry/view decision protects the summary. Memora reads
only two log projections (activity time and nullable stored author name) and
an aggregate count of the entry's comments. Comment text, log action lists
and native author IDs are not returned. Missing historical author records
remain absent; no identity substitution or history repair is performed.
The operation does not create records, add recipients or alter retention,
erasure, audit history or access grants. Existing native schema, database,
backups and deployment-specific logging/retention obligations remain in place.

## Native account address correction

Verification metadata is removed with a changed or erased email so a distinct address cannot inherit proof. Existing anonymization and references are preserved.

## Native factor erasure

The optional encrypted factor record and all recovery digests are removed during anonymization. A private locked projection verifies erasure; normal account projections never return factor data.

## Shared capability boundary

The existing services and their native authorization, transactions, storage,
retention and erasure remain unchanged. Internal inventory and grant snapshots
are not remote APIs. Existing committed-change notifications use the same event
and native entry identities, with an explicit source identifier. No new
processing recipients, credential grants, storage or migration are introduced.

## CRM Settings entry administration

The CRM entry view processes native readable entry identifiers, names,
type labels, structural tags, archive/delete-lock state, connection
counts, timestamps, permitted typed payload and native author/activity
and comment data. Search terms and filters are sent to the same XRM
server. Memora's existing query, profile, access and write transactions
remain the data owners; the UI adds no database table, cache, persistent
browser preferences, audit store, retention interval or external
processor. The feature permission is checked for direct display, JSON
and export requests; entry mutations and detail reads require the native
resource authority. Relationships only list readable peers. Known
protected schema fields and nested protected JSON keys are excluded from
the bounded typed-detail API; free text or unrecognized keys can still
contain confidential/personal information.

The editor does not accept grant changes or protected and JSON fields.
Duplication independently creates a record with the existing owner grant,
rather than cloning ACLs, tags, relationships, documents or comments.
Deletion uses the native entry or file service; retention/deletion of
native rows, physical files, search-index reconciliation and historic
backups remains governed by those existing services and deployment
policy. Native comments include current authenticated author identity.
Archiving is a status change, not erasure.

The authorized browser receives current native list and detail data.
Selected/filter/all exports are capped, field-selectable JSON or CSV
via existing report exporters, or JSON copied to the browser clipboard.
The browser operator is the recipient; downloaded and copied data is not
under server deletion/retention control. It may contain personal data;
operators must protect and remove retained copies in accordance with
their purposes. Requests use the existing same-origin AJAX boundary and
no-store response headers. Client-side state and dialogs are destroyed
on tab unload. No new external network recipient, external transfer,
analytics or credential store is introduced. Host logs, TLS, browser and
operating-system clipboard/history, backups, native retention and
subject-rights procedures remain deployment responsibilities. The
development patch is not evidence of live authorization, successful
retention/deletion, accessibility, or regulatory compliance.

### Entry metadata extension

Schema-defined metadata has the same storage and lifetime as native entry metadata.
The existing entity permissions and transaction pipeline apply. Type discovery reads
entry type/tags and does not create records. Unknown legacy records are not converted;
entry deletion and explicit per-key removal continue to use existing storage semantics.
Metadata may contain personal data; definitions should avoid secrets and data unrelated
to the entry. No third-party transmission is added.
