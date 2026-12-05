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
