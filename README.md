# Authorization API update (2026-10-19)

The active authorization implementation uses the new Framework
`IAuthorizationService`, `IAuthorizationAdministrationService` and
`IAuthorizationCatalogService` contracts. The retired pre-CoreFoundation
authorization catalog name is not an active API. Its current contract is
`Base3\CoreFoundation\Authorization\Api\IAuthorizationCatalogService`.
See [XRM server authorization](../../docs/authorization-xrm-manager.md).
The old examples further below are retained only where they describe native
query, entry and relation behavior.

# Memora

**Memora** is a modular XRM/CRM backend and knowledge graph for the BASE3 framework. It provides a unified entity layer for structured data, relations, metadata, tags, access control, and module-based entry semantics. Built on top of **ResourceFoundation** and backed by **DataHawk** query compilation, Memora offers a flexible and extensible CRUD API for domain entities of many different types.

Memora is designed to act as the central data backbone for BASE3-based applications. It can power classic CRM/XRM scenarios, project and contact management, knowledge bases, reporting, workflow automation, and AI-supported applications.

---

## Table of Contents

1. [Overview](#overview)
2. [Core Concepts](#core-concepts)
3. [Architecture](#architecture)
4. [Service Access](#service-access)
5. [Reading Data](#reading-data)
6. [Creating Data](#creating-data)
7. [Updating Data](#updating-data)
8. [Deleting Data](#deleting-data)
9. [Access Control](#access-control)
10. [Tags, Metadata, Typed Data, and Modules](#tags-metadata-typed-data-and-modules)
11. [Relations and Allocations](#relations-and-allocations)
12. [Profiles and Filtering](#profiles-and-filtering)
13. [Extension Architecture](#extension-architecture)
14. [Practical End-to-End Examples](#practical-end-to-end-examples)
15. [Design Notes](#design-notes)
16. [Resource Service Layer](#resource-service-layer)
17. [Roles and Permissions](#roles-and-permissions)
18. [Microservice Readiness](#microservice-readiness)
19. [License](#license)

---

## DataHawk reporting schema integration

Memora keeps the JSON files in `local/Schema/` as the sole source of its query-schema metadata. Its existing `MemoraQuerySchemaProvider` continues to serve `IMemoraQuerySchemaProvider` to domain queries and also implements DataHawk's `IQuerySchemaDefinitionProvider` with technical scope `memora`. Both paths read the same files; no settings records or additional schema repository are created.

The discoverable `MemoraReportingScopeDefinitionProvider` assigns this technical schema scope to the visible `memora` reporting scope. DataHawk's existing `DataHawkQuerySchemaProviderRegistry`, `CompositeQuerySchemaProvider` and `ReportingScopeRegistry` own selection and composition. Displays can select this reporting scope explicitly and retain their domain/tag filters. Vizion's existing feature authorization remains responsible for allowing schema display; registration alone does not authorize it.

---

## Overview

Memora abstracts a set of relational tables into a consistent entity API.

An entity in Memora consists of:

* a **base entry** in `base3system_sysentry`
* a **type** defined in `base3system_systype`
* an optional **module context** defined in `base3system_sysmodule`
* optional **typed payload data** in a type-specific table
* optional **name** records in `base3system_sysname`
* optional **tags** in `base3system_systag`
* optional **metadata** in `base3system_sysmetadata`
* optional **allocations / relations** in `base3system_sysalloc`
* optional **user access** in `base3system_sysuseraccess`
* optional **group access** in `base3system_sysgroupaccess`
* **roles and permissions** in `base3system_sysrole`, `base3system_syspermission`, `base3system_sysrolepermission`, `base3system_sysuserrole`, and `base3system_sysgrouprole`

The goal is to make all of this accessible through a single service:

```php
Base3\ResourceFoundation\Api\IEntityDataService
```

This service supports:

* `getEntries(array $options = []): array`
* `getEntry(int|string $id, array $options = []): ?array`
* `createEntry(array $data): int|string`
* `updateEntry(int|string $id, array $patch): int|string`
* `deleteEntry(int|string $id): bool`

---

## Core Concepts

### Entity

A Memora entity is the logical business object you work with. Examples may include:

* projects
* contacts
* companies
* tasks
* notes
* knowledge nodes
* custom domain-specific records

### Type

Every entity has a type alias such as:

* `project`
* `contact`
* `company`

The type resolves to a type-specific payload table through `base3system_systype`.

### Module

A module is a higher-level semantic entry configuration stored in `base3system_sysmodule`.

A module can define:

* the target entry type
* one or more default tags via `base3system_sysmoduletag`

This allows Memora to create or query entries through a more application-oriented concept such as:

* `crmproject`
* `crmcontact`
* `crmnote`

instead of always requiring a raw type.

Important design rule:

* a module is primarily a **creation and filtering convenience**, not an immutable property of the entry
* when an entry is created via `module`, Memora resolves the module to `type` and initial module tags
* after creation, later tag updates may intentionally change the effective module classification of the entry

### Typed Data

Each type may have its own payload table. For example, a `project` type may store fields like:

* `name`
* `description`
* `start`
* `expense`

Memora keeps base entry metadata separate from type-specific business data.

### Tags

Tags are simple string labels used for classification and filtering.

### Metadata

Metadata stores arbitrary named values attached to an entry. These values may be strings or JSON-encoded structured content.

### Allocs

Allocs are undirected relations between entities. A new allocation is stored once in `base3system_sysalloc`, while `base3system_sysallocview` exposes both directions for reading. Legacy rows may use either stored orientation; pre-existing duplicate rows can still exist.

### Access

Access is defined on entry level and can be granted to:

* users
* groups

This allows fine-grained control over visibility and edit permissions.

---

## Architecture

Memora is composed of several layers.

### BASE3 Layer

BASE3 provides the plugin system, dependency injection container, routing, output handling, and general application infrastructure.

### ResourceFoundation Layer

ResourceFoundation defines the generic CRUD service interfaces and query abstractions used by Memora.

### DataHawk Layer

DataHawk compiles structured query arrays into executable SQL statements. Memora uses this for:

* reading
* inserting
* updating
* deleting
* transactional execution

### Memora Layer

Memora itself adds:

* entity semantics
* type resolution
* module resolution
* relation handling
* metadata handling
* tag handling
* access control integration
* profile-based option enrichment
* extension-driven query and CRUD pipelines

### Extension-Based Execution

Memora is intentionally modular. Querying, creation, and update logic are distributed into extensions.

This has several advantages:

* features remain isolated and testable
* behavior can be extended without rewriting the main service
* domain-specific additions can be added incrementally

---

## Service Access

Memora is typically resolved through dependency injection as a generic entity service.

```php
use Base3\ResourceFoundation\Api\IEntityDataService;

$memora = $container->get(IEntityDataService::class);
```

Inside BASE3 display classes this is commonly injected via the constructor.

```php
<?php declare(strict_types=1);

namespace Base3\Base3XrmWebsite\Content;

use Base3\CoreFoundation\Api\IDisplay;
use Base3\ResourceFoundation\Api\IEntityDataService;

class ExampleDisplay implements IDisplay {

        public function __construct(private readonly IEntityDataService $entitydataservice) {}

        public static function getName(): string {
                return "exampledisplay";
        }

        public function getOutput(string $out = 'html', bool $final = false): string {
                $entry = $this->entitydataservice->getEntry(42, [
                        'loadname' => true,
                        'loadtags' => true
                ]);

                return '<pre>' . htmlspecialchars(print_r($entry, true)) . '</pre>';
        }

        public function getHelp(): string {
                return 'Example display using Memora.';
        }

        public function setData($data) {}
}
```

---

## Reading Data

### `getEntry()`

Loads one entity by ID.

```php
$entry = $memora->getEntry(19384, [
        'loadtype' => true,
        'loadname' => true,
        'loaddata' => true,
        'loadallocs' => true,
        'loadallocuuids' => true,
        'loadtags' => true,
        'loadaccess' => true,
        'loadmetadata' => true
]);
```

### `getEntries()`

Loads a list of entities matching query options.

```php
$entries = $memora->getEntries([
        'type' => 'project',
        'tag' => ['crm'],
        'loadname' => true,
        'loadtags' => true,
        'limit' => 20
]);
```

### Base Fields

The base fields are always part of the entity result:

* `id`
* `uuid`
* `archive`
* `dellock`
* `connections`
* `etag`
* `created`
* `changed`

### Load Verbs

Memora uses explicit load verbs for optional information.

#### `loadtype`

Loads type information.

#### `loadname`

Loads the current name from `base3system_sysname`.

#### `loaddata`

Loads the typed payload from the type-specific table.

#### `loadallocs`

Loads related entry IDs through `base3system_sysallocview`.

#### `loadallocuuids`

Loads related entry UUIDs through `base3system_sysallocview`.

This is useful when consumers need stable external identifiers instead of local numeric entry IDs. The result is exposed as an `allocuuids` array.

`loadallocs` and `loadallocuuids` are intentionally separate:

* `loadallocs` returns local numeric entry IDs
* `loadallocuuids` returns stable UUID strings of the related entries

#### `loadtags`

Loads tag strings.

#### `loadaccess`

Loads effective access for the current user context.

#### `loadmetadata`

Loads metadata into a `metadata` array.

### Filter Verbs

Examples of supported filter semantics include:

* `entry`
* `type`
* `module`
* `tag`
* `intag`
* `excludetag`
* `archive`
* alloc-related filters depending on installed extensions
* ordering / grouping / limit options depending on installed extensions

### Filter by Module

`module` is supported as a first-class query option.

Example:

```php
$entries = $memora->getEntries([
        'module' => 'crmproject',
        'loadname' => true,
        'loaddata' => true,
        'loadtags' => true
]);
```

Semantics:

* a single module resolves to a required type and its configured module tags
* multiple modules are treated as alternative module definitions
* each individual module block is internally translated to a combination of type and tag filters

### Example with Explicit Filters

```php
$entries = $memora->getEntries([
        'type' => 'project',
        'tag' => ['important', 'crm'],
        'excludetag' => ['archived_marker'],
        'archive' => 0,
        'loadname' => true,
        'loaddata' => true,
        'limit' => 50
]);
```

### Example Result

A typical fully-loaded entity may look like this:

```php
[
        'id' => 19384,
        'uuid' => '36cd2ce7cd5f49f4b700d4022f862fe5',
        'archive' => 0,
        'dellock' => 0,
        'connections' => 2,
        'etag' => '6d2f0d6bc1f64a4f94586d8b07a8f6be',
        'created' => '2026-03-06 10:00:00',
        'changed' => '2026-03-06 10:30:00',
        'type' => 'project',
        'name' => 'Project Alpha',
        'tags' => ['crm', 'important'],
        'allocs' => [19385, 19386],
        'allocuuids' => [
                '36cd2ce7cd5f49f4b700d4022f862fe5',
                '9d4f7f5ad2c14c4292e74afc4f24d87c'
        ],
        'access' => 'edit',
        'metadata' => [
                'source' => 'import',
                'flags' => [
                        'synced' => true
                ]
        ],
        'data' => [
                'id' => 19384,
                'name' => 'Project Alpha',
                'description' => 'Example project',
                'start' => '2026-03-01',
                'expense' => 1200
        ]
]
```

---

## Creating Data

### `createEntry()`

Creates a new entity and returns its ID.

The create payload is extension-based. Depending on the installed create extensions, the following keys are typically supported:

* `type`
* `module`
* `name`
* `data`
* `tags`
* `allocs`
* `useraccess`
* `groupaccess`
* `metadata`

### Create by Type

The classic form uses `type` directly.

```php
$newId = $memora->createEntry([
        'type' => 'project',
        'data' => [
                'name' => 'Minimal Project'
        ]
]);
```

### Create by Module

A module may be used instead of a raw type.

```php
$newId = $memora->createEntry([
        'module' => 'crmproject',
        'name' => 'Project Phoenix',
        'tags' => [
                'important',
                'customer_a'
        ],
        'data' => [
                'name' => 'Project Phoenix',
                'description' => 'Created through module resolution',
                'start' => date('Y-m-d'),
                'expense' => 0
        ]
]);
```

Semantics:

* the module is resolved to its configured type
* the module's configured tags are merged into the create payload
* explicitly provided tags are preserved and deduplicated
* after creation, the entry behaves like a normal entry of the resolved type

### Full Create Example

```php
$newId = $memora->createEntry([
        'type' => 'project',
        'name' => 'Project Phoenix',
        'tags' => [
                'crm',
                'important',
                'customer_a'
        ],
        'allocs' => [
                19384,
                19385
        ],
        'useraccess' => [
                [
                        'user_id' => 2,
                        'mode' => 'owner'
                ],
                [
                        'user_id' => 1,
                        'mode' => 'visitor'
                ]
        ],
        'groupaccess' => [
                [
                        'group_id' => 1,
                        'mode' => 'visitor'
                ]
        ],
        'metadata' => [
                'source' => 'manual',
                'flags' => [
                        'created_by_test' => true
                ]
        ],
        'data' => [
                'name' => 'Project Phoenix',
                'description' => 'Created through Memora',
                'start' => date('Y-m-d'),
                'expense' => 0
        ]
]);
```

### Create Behavior

During creation Memora typically performs the following steps:

1. resolve module and/or type information
2. normalize payload parts
3. insert base entry
4. queue additional inserts for name, tags, allocs, access, metadata, typed data
5. execute queued statements transactionally
6. return the new entry ID

### Notes

* `uuid` and `etag` are generated automatically if not provided.
* `created` and `changed` are set automatically.
* duplicate tags and duplicate access rows are normalized out before insert.
* typed data is limited to fields that exist in the type table metadata.
* missing tag descriptions are created automatically before tag rows are inserted.

---

## Updating Data

### `updateEntry()`

Updates an existing entity using a **patch syntax**.

Only the explicitly provided operations are applied. Fields not mentioned remain unchanged.

This is a key design rule of Memora: updates are **partial and explicit**.

### Supported Update Verbs

The current flat update syntax uses the following keys.

#### Base Entry

```php
'set' => [
        'archive' => 0,
        'dellock' => 0,
        'connections' => 2
]
```

Supported base fields:

* `archive`
* `dellock`
* `connections`

Fields like `id`, `uuid`, `etag`, and `created` are not patchable through `set`.

#### Name

```php
'setname' => 'New Title'
```

Updates or creates the default language name record (`lang_id = 1`).

#### Typed Data

```php
'setdata' => [
        'description' => 'Updated text',
        'expense' => 500
],
'unsetdata' => [
        'start'
]
```

* `setdata` writes values into the type-specific payload table
* `unsetdata` sets the given typed fields to `NULL`
* if the typed row does not exist yet, it is created when `setdata` contains values

#### Metadata

```php
'setmetadata' => [
        'source' => 'api',
        'flags' => [
                'updated' => true
        ]
],
'unsetmetadata' => [
        'temp_key'
]
```

* `setmetadata` inserts or updates metadata keys
* structured values are JSON-encoded automatically
* `unsetmetadata` removes metadata rows by key

#### Tags

```php
'addtags' => ['important'],
'removetags' => ['draft']
```

or:

```php
'replacetags' => ['crm', 'final']
```

Rules:

* `replacetags` must not be combined with `addtags` or `removetags`
* tag values are normalized and deduplicated
* missing tag descriptions are created automatically before new tag rows are inserted
* `replacetags` intentionally may remove module-derived tags from the original create operation

#### Allocs

```php
'addallocs' => [19384, 19385],
'removeallocs' => [19386]
```

or:

```php
'replaceallocs' => [19384, 19385]
```

Rules:

* allocs are undirected
* new allocation rows are stored in canonical ID order in `base3system_sysalloc`
* existing allocation rows in either ID order represent the same undirected relationship; adding an existing peer preserves its row ID and any allocation data
* `replaceallocs` must not be combined with `addallocs` or `removeallocs`

#### User Access

```php
'adduseraccess' => [
        [
                'user_id' => 5,
                'mode' => 'visitor'
        ]
],
'removeuseraccess' => [
        [
                'user_id' => 1,
                'mode' => 'visitor'
        ]
]
```

or:

```php
'replaceuseraccess' => [
        [
                'user_id' => 2,
                'mode' => 'owner'
        ],
        [
                'user_id' => 7,
                'mode' => 'moderator'
        ]
]
```

Valid user modes:

* `visitor`
* `moderator`
* `owner`

Removal is always done by complete combination:

* `entry_id`
* `user_id`
* `mode`

#### Group Access

```php
'addgroupaccess' => [
        [
                'group_id' => 1,
                'mode' => 'visitor'
        ]
],
'removegroupaccess' => [
        [
                'group_id' => 1,
                'mode' => 'visitor'
        ]
]
```

or:

```php
'replacegroupaccess' => [
        [
                'group_id' => 1,
                'mode' => 'moderator'
        ]
]
```

Valid group modes:

* `visitor`
* `moderator`

### Full Update Example

```php
$memora->updateEntry(19384, [
        'set' => [
                'archive' => 0,
                'connections' => 3
        ],
        'setname' => 'Project Alpha Updated',
        'setdata' => [
                'description' => 'Updated via patch',
                'expense' => 900
        ],
        'unsetdata' => [
                'start'
        ],
        'addtags' => [
                'updated',
                'priority'
        ],
        'removetags' => [
                'draft'
        ],
        'addallocs' => [
                19385
        ],
        'removeallocs' => [
                19386
        ],
        'adduseraccess' => [
                [
                        'user_id' => 9,
                        'mode' => 'visitor'
                ]
        ],
        'addgroupaccess' => [
                [
                        'group_id' => 4,
                        'mode' => 'visitor'
                ]
        ],
        'setmetadata' => [
                'source' => 'api',
                'flags' => [
                        'updated' => true
                ]
        ],
        'unsetmetadata' => [
                'old_temp_key'
        ]
]);
```

### Replace Example

```php
$memora->updateEntry(19384, [
        'replacetags' => ['crm', 'final'],
        'replaceallocs' => [19390, 19391],
        'replaceuseraccess' => [
                [
                        'user_id' => 2,
                        'mode' => 'owner'
                ]
        ],
        'replacegroupaccess' => [
                [
                        'group_id' => 1,
                        'mode' => 'visitor'
                ]
        ]
]);
```

### Update Behavior

During update Memora typically performs the following steps:

1. load the current entry including access context
2. verify the entry exists
3. verify current user has `edit` access
4. reject update if `dellock` is set
5. normalize and validate patch parts through update extensions
6. queue SQL operations in `transaction_queries`
7. execute all operations in one transaction
8. update the base entry `changed` timestamp

### Error Handling

Updates throw exceptions for invalid situations such as:

* unknown or unsupported patch shape
* invalid field values
* conflicting verbs like `replacetags` + `addtags`
* missing edit access
* missing entry
* invalid type payload updates

---

## Deleting Data

### `deleteEntry()`

Deletes an entity by ID.

```php
$deleted = $memora->deleteEntry(19384);
```

### Delete Behavior

Deletion succeeds only if:

* the entry exists
* current user has `edit` access
* `dellock` is not set

The base entry row is deleted from `base3system_sysentry`. Related rows are expected to be removed through foreign key cascades where configured.

### Example

```php
$id = 19384;

$before = $memora->getEntry($id, [
        'loadname' => true,
        'loaddata' => true,
        'loadtags' => true,
        'loadallocs' => true,
        'loadmetadata' => true
]);

$deleted = $memora->deleteEntry($id);

$after = $memora->getEntry($id, [
        'loadname' => true,
        'loaddata' => true,
        'loadtags' => true,
        'loadallocs' => true,
        'loadmetadata' => true
]);
```

---

## Access Control

Memora entry access is intentionally entry-specific and is based on direct user and group grants.

The active entry ACL tables are:

* `base3system_sysuseraccess`
* `base3system_sysgroupaccess`

Roles and permissions are not stored as entry-level ACL rows. They describe general capabilities such as administration, creation, and management rights. The old `base3system_sysroleaccess` model is retired and must not be used by active Memora code.

### User Access Table

`base3system_sysuseraccess`

Fields:

* `entry_id`
* `user_id`
* `mode`

Valid modes:

* `visitor`
* `moderator`
* `owner`

Mapping:

* `visitor` gives read access
* `moderator` gives edit access
* `owner` gives edit access and records entry-specific ownership

`owner` is deliberately user-entry specific. It is not a global role and should not be modeled as a permission.

### Group Access Table

`base3system_sysgroupaccess`

Fields:

* `entry_id`
* `group_id`
* `mode`

Valid modes:

* `visitor`
* `moderator`

Mapping:

* `visitor` gives read access
* `moderator` gives edit access

### Public and Default Access

The existing public/default model remains valid:

```text
public user id   = 1
default group id = 1
```

Typical public/default rows are still represented through `sysuseraccess` or `sysgroupaccess`, not through roles.

### Effective Access

When `loadaccess` is used, Memora resolves the current user context into an effective access string:

* `edit`
* `view`
* `none`

The effective result is derived from:

```text
1. direct user access rows
2. group access rows inherited through user group membership
3. public/default access rows where applicable
4. admin bypass through the Usermanager permission model
```

Typical mapping:

```text
Permission entry/admin  -> edit
user owner/moderator    -> edit
group moderator         -> edit
user/group visitor      -> view
otherwise               -> none
```

### Admin Bypass

Admins are no longer represented through `sysroleaccess`.

The admin bypass is checked through the active Usermanager permission model:

```php
use Base3\CoreFoundation\Usermanager\Permission;

$authorization->decide(new AuthorizationRequest('base3', Permission::for('entry', 'admin')))->isAllowed();
```

If this returns `true`, query filtering and `loadaccess` may treat the current user as having `edit` access to entries.

This requires the active Usermanager implementation to return effective roles and permissions correctly. A stale external Usermanager that only returns `User::$role` without `roles` and `permissions` is not sufficient for the new RBAC path.

### Query Protection

Memora applies access restrictions at query level through access-related query extensions, so users only see entries they are allowed to access.

The conceptual condition is:

```text
entry is visible when
  current user has Permission::for('entry', 'admin')
  OR direct user access matches
  OR group access matches through current user group membership
  OR public/default user or group access applies
```

A direct `getEntry($id)` lookup should not be hidden by user profile filters, but it still remains protected by ACL/admin checks.

Roles and permissions are described in detail in [Roles and Permissions](#roles-and-permissions).

---

## Tags, Metadata, Typed Data, and Modules

### Tags

Tags are lightweight string classifications.

Good use cases:

* labels
* categories
* workflow states
* reporting filters

### Metadata

Metadata is suited for structured context that should not become part of the formal type schema.

Good use cases:

* import markers
* sync states
* integration payloads
* flags
* debugging context
* external IDs

### Typed Data

Typed data belongs to the formal business schema of the entity type.

Good use cases:

* project dates
* contact fields
* financial values
* workflow-specific columns

### Modules

Modules provide a higher-level application entry point for:

* UI creation flows
* module-specific read filters
* default tag enrichment
* type abstraction

They are useful when the application wants to think in business contexts instead of raw schema types.

Example:

* module `crmproject`
* resolves to type `project`
* adds the tag `crm`

### Rule of Thumb

Use:

* **typed data** for business fields that belong to the type schema
* **metadata** for flexible technical or contextual fields
* **tags** for quick categorization and filtering
* **modules** for application-level defaults and initial classification at create/query time

---

## Relations and Allocations

Allocs represent undirected relations between entities.

The physical table is:

* `base3system_sysalloc`

Fields:

* `id`
* `entry_id_1`
* `entry_id_2`

Uniqueness is enforced on:

* `(entry_id_1, entry_id_2)`

For reading, Memora uses the view:

* `base3system_sysallocview`

Fields:

* `id`
* `entry_id`
* `peer_id`

This view mirrors every stored relation in both directions, so a single stored relation can be read naturally from either side.

Example:

If the table stores:

```text
entry_id_1 = 10
entry_id_2 = 20
```

then the view exposes:

```text
entry_id = 10, peer_id = 20
entry_id = 20, peer_id = 10
```

This makes relation reads simple while keeping writes normalized.

### Loading Allocation Identifiers

Memora can expose allocation targets in two different forms.

Use `loadallocs` when the application wants local numeric entry IDs:

```php
$entries = $memora->getEntries([
        'type' => 'project',
        'loadallocs' => true
]);
```

Result:

```php
[
        'id' => 10,
        'allocs' => [20, 30]
]
```

Use `loadallocuuids` when the application needs stable UUID references:

```php
$entries = $memora->getEntries([
        'type' => 'project',
        'loadallocuuids' => true
]);
```

Result:

```php
[
        'id' => 10,
        'uuid' => '36cd2ce7cd5f49f4b700d4022f862fe5',
        'allocuuids' => [
                '9d4f7f5ad2c14c4292e74afc4f24d87c',
                'aa477208c4fb4a8f94db7e0875f92f63'
        ]
]
```

This avoids N+1 lookups when exported data or external integrations need UUID-based relations.

---

## Profiles and Filtering

Memora supports profile-based option enrichment through `IMemoraProfileService`.

A profile may transparently append or merge options such as:

* `module`
* `tag`
* `excludetag`
* `excludealloc`
* `archive`

This allows user-specific or context-specific filtering rules without changing each query call manually.

Example idea:

* automatically hide archived entries
* automatically exclude technical tags
* automatically narrow queries to a work context
* automatically bind a user session to a module-specific entry slice

---

## Extension Architecture

Memora is intentionally built around extensions.

### Query Extensions

Interface:

```php
Base3\Memora\Api\IMemoraQueryExtension
```

Responsibilities:

* decide if they apply to given query options
* modify the structured query before execution
* post-process result rows after execution

Examples:

* `BaseFieldsExtension`
* `LoadNameExtension`
* `LoadDataExtension`
* `LoadTagsExtension`
* `LoadMetadataExtension`
* `LoadAccessExtension`
* `LoadAllocsExtension`
* `LoadAllocUuidsExtension`
* `FilterByTypeExtension`
* `FilterByTagExtension`
* `FilterByModuleExtension`

### Create Extensions

Interface:

```php
Base3\Memora\Api\IMemoraCreateExtension
```

Responsibilities:

* validate and normalize create payload parts
* resolve context such as module and type information
* insert base and related rows
* contribute transaction statements

Examples:

* `CreateModuleResolverCreateExtension`
* `CreateTypeResolverCreateExtension`
* `CreateBaseEntryCreateExtension`
* `CreateNameCreateExtension`
* `CreateTagsCreateExtension`
* `CreateAllocsCreateExtension`
* `CreateUserAccessCreateExtension`
* `CreateGroupAccessCreateExtension`
* `CreateTypedDataCreateExtension`
* `CreateMetadataCreateExtension`

### Update Extensions

Interface:

```php
Base3\Memora\Api\IMemoraUpdateExtension
```

Responsibilities:

* validate and normalize patch parts
* add update/insert/delete statements to the transaction queue
* implement partial mutation semantics per domain

Examples:

* `UpdateBaseEntryUpdateExtension`
* `UpdateNameUpdateExtension`
* `UpdateTypedDataUpdateExtension`
* `UpdateMetadataUpdateExtension`
* `UpdateTagsUpdateExtension`
* `UpdateAllocsUpdateExtension`
* `UpdateUserAccessUpdateExtension`
* `UpdateGroupAccessUpdateExtension`
* `UpdateTouchUpdateExtension`

### Benefits of the Extension Model

* clean separation of concerns
* easier debugging and testing
* incremental feature growth
* type/domain-specific customization
* better maintainability than monolithic CRUD logic

---

## Practical End-to-End Examples

### Example: Create and Reload by Type

```php
$newId = $memora->createEntry([
        'type' => 'project',
        'name' => 'Project Delta',
        'tags' => ['crm', 'new'],
        'metadata' => [
                'source' => 'manual'
        ],
        'data' => [
                'name' => 'Project Delta',
                'description' => 'Created through README example',
                'expense' => 0
        ]
]);

$entry = $memora->getEntry($newId, [
        'loadtype' => true,
        'loadname' => true,
        'loaddata' => true,
        'loadtags' => true,
        'loadmetadata' => true
]);
```

### Example: Create and Reload by Module

```php
$newId = $memora->createEntry([
        'module' => 'crmproject',
        'name' => 'Project Delta',
        'tags' => ['new'],
        'metadata' => [
                'source' => 'manual',
                'module' => 'crmproject'
        ],
        'data' => [
                'name' => 'Project Delta',
                'description' => 'Created through module-based README example',
                'expense' => 0
        ]
]);

$entry = $memora->getEntry($newId, [
        'loadtype' => true,
        'loadname' => true,
        'loaddata' => true,
        'loadtags' => true,
        'loadmetadata' => true
]);
```

### Example: Query by Module

```php
$entries = $memora->getEntries([
        'module' => 'crmproject',
        'loadname' => true,
        'loaddata' => true,
        'loadtags' => true
]);
```

### Example: Add Metadata and Tags Later

```php
$memora->updateEntry($newId, [
        'addtags' => ['reviewed'],
        'setmetadata' => [
                'qa_status' => 'passed',
                'flags' => [
                        'ready' => true
                ]
        ]
]);
```

### Example: Replace Access Rules

```php
$memora->updateEntry($newId, [
        'replaceuseraccess' => [
                [
                        'user_id' => 2,
                        'mode' => 'owner'
                ],
                [
                        'user_id' => 8,
                        'mode' => 'moderator'
                ]
        ],
        'replacegroupaccess' => [
                [
                        'group_id' => 1,
                        'mode' => 'visitor'
                ]
        ]
]);
```

### Example: Replace Relations Completely

```php
$memora->updateEntry($newId, [
        'replaceallocs' => [19384, 19385, 19390]
]);
```

### Example: Archive Entry

```php
$memora->updateEntry($newId, [
        'set' => [
                'archive' => 1
        ]
]);
```

### Example: Delete Entity

```php
$deleted = $memora->deleteEntry($newId);
```

---

## Design Notes

### Explicitness Over Magic

Memora prefers explicit verbs for loading and patching.

This is why the API uses:

* `loadtags` instead of implicit relation loading
* `setmetadata` instead of silently merging arbitrary top-level keys
* `replacetags` instead of guessing intended semantics from `tags = [...]`
* `module` as an explicit create/query concept instead of hidden application heuristics

### Partial Updates

`updateEntry()` never overwrites unspecified fields.

This is essential for:

* safe API usage
* predictable patch semantics
* composable update operations
* extension-based mutation handling

### Canonical Relation Storage

Undirected relations are stored in one canonical row only. Read symmetry is created through a database view.

### Transactional Mutation

Multi-part create and update operations are executed transactionally so that related changes remain consistent.

### Modules Are Not Immutable

A module-based create operation may initialize an entry with module-derived tags, but later tag updates may intentionally change that classification.

This is by design. Memora treats modules as:

* a creation convenience
* a query convenience
* an application-level semantic layer

but not as a permanently enforced invariant on the stored entry.

---

---

## Resource Service Layer

Memora is not only a table set. It is the concrete BASE3 resource backend for XRM-style entity data.
The public service boundary is intentionally expressed through `ResourceFoundation` interfaces.
This keeps consumer plugins independent from Memora table names, DataHawk query shapes, and create/update extension verbs.

The main rule is:

```text
Consumer code depends on ResourceFoundation interfaces.
Memora provides the concrete implementation.
Project plugins decide the final binding.
```

The default Memora plugin binds the ResourceFoundation service slots to Memora implementations with `IContainer::NOOVERWRITE` where the slot is final-facing and replaceable.
This means Memora can serve as the normal default implementation while a project plugin can deliberately replace a specific service later.

### Service overview

Memora currently provides these native and ResourceFoundation-backed services:

```text
Base3\ResourceFoundation\Api\IEntityDataService      -> Base3\Memora\Service\MemoraEntityDataService
Base3\ResourceFoundation\Api\IEntityFileService      -> Base3\Memora\Service\MemoraEntityFileService
Base3\ResourceFoundation\Api\IEntityProfileService   -> Base3\Memora\Service\MemoraProfileService
Base3\CoreFoundation\Authorization\Api\IAuthorizationCatalogService -> Base3\Memora\Service\MemoraAuthorizationCatalogService
Base3\CoreFoundation\Authorization\Api\IAuthorizationService        -> Base3\Memora\Service\MemoraResourceAuthorizationService (xrm entry authority)
Base3\CoreFoundation\Authorization\Api\IAuthorizationAdministrationService -> Base3\Memora\Service\MemoraEntryAuthorizationAdministrationService
Base3\ResourceFoundation\Api\IEntityRelationService  -> Base3\Memora\Service\MemoraRelationService
Base3\ResourceFoundation\Api\IEntityMetadataService  -> Base3\Memora\Service\MemoraMetadataService
Base3\ResourceFoundation\Api\IEntityTagService       -> Base3\Memora\Service\MemoraTagService
Base3\ResourceFoundation\Api\IEntityStructureService -> Base3\Memora\Service\MemoraStructureService
Base3\ResourceFoundation\Api\IEntityActivityService  -> Base3\Memora\Service\MemoraActivityService
Base3\ResourceFoundation\Api\IEntityUserDataService  -> Base3\Memora\Service\MemoraUserDataService
Base3\ResourceFoundation\Api\IFileStorage            -> Base3\FileBridge\Local\LocalFileStorage
```

Memora also keeps Memora-specific internal services:

```text
Base3\Memora\Api\IMemoraQuerySchemaProvider
Base3\Memora\Api\IMemoraQueryCompiler
Base3\Memora\Api\IMemoraQueryService
Base3\Memora\Api\IMemoraRoleResolver
```

These are implementation details of the Memora backend and should not normally be consumed by reusable feature plugins.

### Removed local profile interface

The profile service no longer uses a Memora-local public profile interface.
There is deliberately no compatibility alias for the old `MemoraApiIMemoraProfileService`.

Use this instead:

```php
use Base3\ResourceFoundation\Api\IEntityProfileService;
```

This is intentional. Profiles are a resource concern, not a Memora-only API concern.

### Internal base service

Most concrete Memora services share structured query and table-write behavior.
That shared behavior lives in:

```text
Base3\Memora\Service\AbstractMemoraTableService
```

This class is an internal convenience base class. It centralizes repetitive work such as:

```text
fetchRows()
fetchRow()
insertRow()
insertRows()
updateRows()
deleteRows()
transaction()
fields()
fld()
eq()
neq()
in()
and()
or()
normalizeId()
normalizeIds()
normalizeStrings()
```

It should not be used as a public API. It is there to keep service implementations consistent and small.
Consumer plugins should use ResourceFoundation interfaces instead.

### Entry-aspect services

Several services modify aspects of an entry. These services should normally use the existing `IEntityDataService::updateEntry()` pipeline instead of writing aspect tables manually.

Examples:

```text
MemoraRelationService  -> addallocs, removeallocs, replaceallocs
MemoraMetadataService  -> setmetadata, unsetmetadata
MemoraTagService       -> addtags, removetags, replacetags
MemoraEntityDataService -> replaceuseraccess, replacegroupaccess (native update extensions)
```

This preserves the existing extension pipeline and keeps behavior consistent with direct calls to `MemoraEntityDataService`.
The extension pipeline remains the single place for transactional mutation, validation, normalization, and permission-sensitive update behavior.

### Direct system-table services

Some services manage Memora system structures that are not normal entry aspects.
Those services may write directly through structured queries:

```text
MemoraProfileService    -> base3system_sysprofile
MemoraAuthorizationCatalogService -> roles, permissions, role permissions, user roles, group roles, user groups
MemoraStructureService  -> types, modules, scopes
MemoraActivityService   -> logs and comments
MemoraUserDataService   -> per-user entry data
```

This split is deliberate:

```text
Entry aspect data       -> go through entry create/update pipelines when possible
Memora control records  -> use direct structured query service methods
```

### Example: relation service

```php
use Base3\ResourceFoundation\Api\IEntityRelationService;

final class ProjectRelations {

        public function __construct(
                private readonly IEntityRelationService $relations
        ) {}

        public function replaceProjectEntries(int $projectId, array $entryIds): void {
                $this->relations->replaceRelations($projectId, $entryIds);
        }
}
```

The service hides the concrete `sysalloc` representation and delegates to the existing Memora update pipeline.

### Example: metadata service

```php
use Base3\ResourceFoundation\Api\IEntityMetadataService;

$metadataService->setMetadata($entryId, [
        'external_id' => 'abc-123',
        'source' => 'import'
]);

$value = $metadataService->getMetadataValue($entryId, 'external_id');
```

### Example: tag service

```php
use Base3\ResourceFoundation\Api\IEntityTagService;

$tagService->addEntryTags($entryId, ['crm', 'important']);
$tagService->removeEntryTags($entryId, ['old']);
$tagService->replaceEntryTags($entryId, ['crm', 'customer']);
```

### Example: user data service

```php
use Base3\ResourceFoundation\Api\IEntityUserDataService;

$userDataService->setUserData($entryId, [
        'pinned' => true,
        'last_opened_tab' => 'details'
]);
```

User data is intentionally separate from metadata:

```text
metadata       = entry-wide, technical, shared
entryuserdata  = user-specific, personal, UI/state-like
```

---

## Roles and Permissions

Memora supports RBAC administration through ResourceFoundation, but RBAC is separate from entry-level ACL.

Entry-level access remains stored only in:

```text
base3system_sysuseraccess
base3system_sysgroupaccess
```

Reusable roles and permissions are stored in:

```text
base3system_sysrole
base3system_syspermission
base3system_sysrolepermission
base3system_sysuserrole
base3system_sysgrouprole
base3system_sysusergroup
```

The old table below is retired:

```text
base3system_sysroleaccess
```

It should not exist in active schemas, should not be registered by the query schema provider, and should not be used by create/update payloads.

### Separation of Responsibilities

The current model deliberately separates two questions:

```text
Who may access this concrete entry?
What general capabilities does this user have?
```

Entry ACL answers the first question:

```text
entry <-> user  with mode visitor | moderator | owner
entry <-> group with mode visitor | moderator
```

RBAC answers the second question:

```text
user/group <-> role
role       <-> permission
permission = scope + permission
```

This keeps ownership and per-entry collaboration separate from reusable authorization capabilities.

### Role Table

`base3system_sysrole`

Typical fields:

* `id`
* `name`
* `label`
* `info`
* `archive`
* `created`
* `changed`

Roles are named responsibility bundles.

Examples:

```text
admin
member
visit
crm_manager
content_editor
```

A role should not contain `scope` or `permission` columns. Permission semantics are attached through `base3system_sysrolepermission`.

### Permission Table

`base3system_syspermission`

Typical fields:

* `id`
* `scope`
* `permission`
* `label`
* `info`
* `archive`
* `created`
* `changed`

A permission is atomic and is addressed by the pair:

```text
scope + permission
```

Examples:

```text
system/admin
entry/admin
entry/create
user/manage
group/manage
role/manage
```

In PHP, permissions are usually addressed through the Usermanager model:

```php
use Base3\CoreFoundation\Usermanager\Permission;

Permission::for('entry', 'admin');
Permission::for('entry', 'create');
Permission::for('role', 'manage');
```

### Role-Permission Assignment

`base3system_sysrolepermission`

Fields:

* `role_id`
* `permission_id`

This table connects reusable roles to reusable permissions.

Example concept:

```text
role admin -> system/admin
role admin -> entry/admin
role admin -> entry/create
role admin -> user/manage
role admin -> group/manage
role admin -> role/manage
```

### User and Group Role Assignment

Roles can be assigned directly to users:

```text
base3system_sysuserrole
```

or indirectly through groups:

```text
base3system_sysgrouprole
base3system_sysusergroup
```

Effective user roles are the union of:

```text
1. roles directly assigned to the user
2. roles assigned to groups the user belongs to
```

Effective permissions are the permissions attached to those effective roles.

### Admin and Entry Permissions

The key permission for bypassing entry ACL is:

```text
scope      = entry
permission = admin
```

If the active Usermanager reports that the current user can `entry/admin`, Memora treats the user as an entry admin.

Conceptual check:

```php
use Base3\CoreFoundation\Usermanager\Permission;

if ($authorization->decide(new AuthorizationRequest('base3', Permission::for('entry', 'admin')))->isAllowed()) {
        // Current user may bypass normal entry ACL filtering.
}
```

`entry/admin` is not the same as being owner of each entry. It is an administrative bypass for entry access checks.

Entry-specific ownership still belongs to:

```text
base3system_sysuseraccess.mode = owner
```

### Creating and Updating Roles

The BASE3 authorization catalog service is:

```text
Base3\CoreFoundation\Authorization\Api\IAuthorizationCatalogService
Base3\Memora\Service\MemoraAuthorizationCatalogService
```

It manages roles and permissions without exposing Memora's internal table handling to consumers.

Create a role:

```php
use Base3\CoreFoundation\Authorization\Api\IAuthorizationCatalogService;

$roleId = $accessService->createRole([
        'name' => 'content_editor',
        'label' => 'Content Editor',
        'info' => 'May create and edit content entries'
]);
```

Create a permission:

```php
$permissionId = $accessService->createPermission([
        'scope' => 'entry',
        'permission' => 'create',
        'label' => 'Create entries',
        'info' => 'May create entries'
]);
```

Assign permissions to a role:

```php
$accessService->replaceRolePermissions($roleId, [
        $permissionId
]);
```

A role can also be created with permission references when the implementation supports the payload shape:

```php
$roleId = $accessService->createRole([
        'name' => 'crm_manager',
        'label' => 'CRM Manager',
        'permissions' => [
                [
                        'scope' => 'entry',
                        'permission' => 'admin'
                ],
                [
                        'scope' => 'user',
                        'permission' => 'manage'
                ]
        ]
]);
```

### Assigning Roles to Users and Groups

Replace the direct roles of one user:

```php
$accessService->replaceUserRoles(2, [
        $roleId
]);
```

Replace the roles of one group:

```php
$accessService->replaceGroupRoles(1, [
        $roleId
]);
```

Read effective roles for a user:

```php
$roles = $accessService->getEffectiveUserRoles(2);
```

Read permissions for a role:

```php
$permissions = $accessService->getRolePermissions($roleId);
```

### Entry Access Is Still User/Group Only

Create payloads may include entry ACL rows like this:

```php
$id = $memora->createEntry([
        'type' => 'note',
        'name' => 'Internal note',
        'useraccess' => [
                [
                        'user_id' => 2,
                        'mode' => 'owner'
                ]
        ],
        'groupaccess' => [
                [
                        'group_id' => 1,
                        'mode' => 'visitor'
                ]
        ]
]);
```

Update payloads may replace entry ACL rows like this:

```php
$memora->updateEntry($id, [
        'replaceuseraccess' => [
                [
                        'user_id' => 2,
                        'mode' => 'owner'
                ],
                [
                        'user_id' => 8,
                        'mode' => 'moderator'
                ]
        ],
        'replacegroupaccess' => [
                [
                        'group_id' => 1,
                        'mode' => 'visitor'
                ]
        ]
]);
```

The following payload keys are retired and must not be used:

```text
roleaccess
addroleaccess
removeroleaccess
replaceroleaccess
```

The following service method is also retired and must not be exposed in active ResourceFoundation implementations:

```text
replaceEntryRoleAccess()
```

### Migration Notes

A current Memora installation should use:

```text
base3system_sysrole
base3system_syspermission
base3system_sysrolepermission
base3system_sysuserrole
base3system_sysgrouprole
base3system_sysusergroup
```

It should not use:

```text
base3system_sysroleaccess
```

When migrating from the old role-access model:

1. keep `base3system_sysuseraccess` and `base3system_sysgroupaccess`
2. remove `base3system_sysroleaccess` from schema registration
3. remove create/update role-access extensions
4. create `base3system_syspermission`
5. create `base3system_sysrolepermission`
6. move role semantics from `sysrole.scope/sysrole.permission` into permissions
7. assign permissions to roles through `sysrolepermission`
8. make the active Usermanager return effective roles and permissions

---

## Microservice Readiness

The service contracts implemented by Memora are designed to be proxied through a project plugin.
The provider runtime can expose local Memora services as microservices, while a consumer runtime can bind ResourceFoundation proxies to those remote endpoints.

Provider-side flow:

```text
remote caller
  -> microservice receiver
  -> Base3XrmWebsite microservice class
  -> ResourceFoundation service interface
  -> Memora service implementation
  -> Memora tables / extension pipeline
```

Consumer-side flow:

```text
consumer plugin
  -> ResourceFoundation proxy
  -> microservice connector
  -> remote Base3XrmWebsite endpoint
  -> Memora implementation on provider side
```

This is why the public service contracts live in ResourceFoundation instead of Memora.
Memora remains the concrete implementation plugin, while ResourceFoundation defines the stable API surface.


## License

Memora is part of the BASE3 ecosystem and distributed under the terms of the **GNU General Public License v3.0 (GPL-3.0)**.


## Native group resolver in host composition

Memora registers `IMemoraRoleResolver` using `IContainer::NOOVERWRITE` so a
project plugin may supply a host-specific trusted identity adapter. The default
`MemoraRoleResolver` remains unchanged and remains the default for every host
that does not register its own resolver. In XRM, the host adapter presents
only configured existing native group memberships for a verified service
credential; Memora keeps enforcing its native entry ACL. This is not a new
ACL engine and does not modify the user/group schema.


## SQL entry search (5.1.0)

`IEntityDataService::getEntries()` accepts the additional Memora option `specialsearch` (UTF-8 text, maximum 512 bytes and 16 terms). Terms are combined with AND; each term can match a phonetic word prefix, a system tag, a type label or a visible linked tag. Existing type, module, archive and native access restrictions remain in force. The returned entry name prefers the current native user language and otherwise the default language. This is an entity selection search, independent of embedding retrieval.

```php
$entries = $entityDataService->getEntries([
	'module' => 'crmcontact',
	'specialsearch' => 'Müler',
	'loadname' => true,
	'loadtype' => true,
	'archive' => 'none',
	'limitcount' => 10
]);
```

The existing BASE3 worker discovers `memorasearchindexjob`. It runs at most 100 entries per call and records its progress in the existing state store (`memora.searchindex.cursor.v1`). The initial scan replaces existing index rows entry by entry; subsequent calls use the entry modification timestamp and ID. A two-minute cutoff allows ordinary writes to settle. XRM and Oldservice must use the same timestamp timezone, and writes must update the owning entry's `changed` timestamp. The existing SQL index table and entry table must use InnoDB; unsupported or unavailable storage causes an explicit job error, not a destructive rebuild. No schema migration is performed. A database advisory lock prevents concurrent runs of this job.

Index data is in the existing `base3system_syssearch` table, with entry ID, language ID and reversed decimal phonetic code (at most 19 digits). The algorithm is supplied by PhpStack, not the agent system. Oldservice's historic index writer must be retired before the initial scan. A complete initial scan is necessary because the old Cologne algorithm differs from the current one. For production cutover, stop writes and searches while replacing incompatible index data, back up the index and the job cursor, run the initial scan and verify the search before resuming service.

Tests: `php plugin/Memora/test/Service/MemoraSearchIndexSmoke.php` from the XRM root exercises batch processing, locking, engine rejection, transaction rollback, resume, language rows, secret exclusion, updates and deletions with a database double. It does not replace integration tests against the deployed MySQL/MariaDB database.


### SQL search collation correction (5.1.1)

The `specialsearch` literal substring predicates for system tags, type labels and linked tags cast both operands of `LOCATE` to `CHAR CHARACTER SET utf8mb4`. This uses the database server's default collation for utf8mb4 consistently, even when source columns have different collations. Literal search input is still represented by numeric `CHAR` arguments; no user-controlled SQL syntax is emitted. The existing query filters, language selection, ACL, numeric phonetic predicates and index format are unchanged. No schema migration, index rebuild or worker-state reset is required for this correction.

Run the compiler and data fixture regression with `python3 plugin/Memora/test/Search/search_query_fixture.py` from the XRM root. Its SQLite translation does not test native MySQL/MariaDB collation rules. `test/Search/SearchCollationRegression.sql` is the corresponding native SQL smoke test for mixed utf8mb4 collations (temporary table only; use a test database). It must report `PASS` for every check on the target backend. The text comparison follows the server's utf8mb4 default collation rather than each source column's individual collation.

## Internal inventory snapshots

`IMemoraInventoryReader` exposes fixed, read-only server-side inventory operations implemented by `MemoraEntityDataService`. They reuse the native query extensions, without the interactive profile and actor-dependent ACL projections. The existing public entity methods and their access extensions remain unchanged; request options cannot enable the inventory methods. `IMemoraInventoryGrantReader` reuses the native ACL read in `MemoraEntryAuthorizationAdministrationService` and returns the original direct user and group grants with `editable=false`. These APIs are for trusted background index maintenance only, not public request endpoints, permission decisions or agent tools. Consumers must retain native ACL metadata and enforce native authorization at retrieval. Failed DataHawk queries surface as exceptions at the existing Memora query adapter; a failed read is never a successful empty page. Native XRM reserves `type_id = 1` for reference placeholders, including moved-away entries. The page and exact content operations exclude that type using the native query before pagination. This does not exclude archived or private local entries. The relation lookup intentionally retains reference placeholders so their UUIDs remain available. No native rows are changed.

## Native entry change events

`MemoraEntityDataService` uses the existing `IEventManager` to publish `Base3\Memora\Event\MemoraEntryChangedEvent` after a successful native create, update or delete. The event identifies the primary native entry and affected relation peers, not content or ACL values. Entry tag and direct grant administration already delegate to `updateEntry()` and therefore use the same notification. No event is emitted for a rejected native write or failed transaction. A relation replacement includes both previous and requested peers; a deletion includes peers read before removal. The existing XRM runtime supplies the shared event manager (Base3Template/MissionBay composition); other Memora hosts must supply that standard service. Memora does not depend on an embedding or vector-store plugin.

Observers must not interpret a notification as a permission decision. Notifications are post-commit, not a transactional outbox. Failures in notification delivery or optional peer discovery are logged by exception class and do not turn an already successful native write into a failure. Consumers must retain their authoritative reconciliation. Concurrent changes between a peer read and the native transaction may be discovered by that reconciliation. Normal native authorization remains unchanged.

The internal `IMemoraInventoryReader::getInventoryEntries()` accepts an optional list of native type aliases. It applies the existing `FilterByTypeExtension` before the cursor page limit; null enumerates all local content, an empty list selects none. Interactive access and the existing exact/reference lookups are unchanged.

## Native bounded read queries

The existing `MemoraEntityDataService` implements `IMemoraEntryReadService` and remains the native owner of the entry selection. The interface is registered as an alias of that service, not an inventory reader or a second SQL backend. The query extensions and DataHawk compile the selection, including nested relationship subqueries. Current native actor access applies to the origin and each related entry before pagination, counting or aggregation. These reads intentionally do not apply the interactive UI profile. Archive selection is explicit and defaults to `all`; `none` selects active entries and `archived` selects archived entries. Reserved reference-only rows have no local typed content and are excluded from these reads.

Criteria are combined with AND. `entry_ids`, `entry_uuids`, `types`, `modules` accept lists (OR within each list). A module resolves its registered type and all required system tags. `system_tags_all`, `system_tags_any`, `system_tags_none` have their respective AND, OR and exclusion meanings, separate from connected entries of type `tag`. Explicit empty selection lists do not broaden a query. `search` accepts `query`, `mode` (`auto`, `phonetic`, `keyword`, `contains`, `exact`, `phrase`, `prefix`), `required_terms`, `any_terms`, and `excluded_terms`. Auto and phonetic reuse the existing Cologne search index; auto also uses the native tag/type search and system tag descriptions. Other modes compare readable source fields; phrase means a contiguous word sequence within a field, not across unrelated fields. Exact identifiers should use explicit field conditions. The phonetic index keeps its existing asynchronous refresh lifecycle.

`where` accepts one `{field, operator, value}` condition or nested `and`, `or`, `not` expressions (depth 4). Fields include `entry_id`, `entry_uuid`, `name`, `type`, `archive`, `dellock`, `created`, `changed`, registered `data.FIELD` and `metadata.KEY` with an optional JSON object-key `path`. Typed fields require a single selected type or the condition's `type`. Operators and scalar types are validated against the field definition. Date/time values retain the native database timezone. `related` takes `[{operator: "exists" | "not_exists", query: {...}}]`, using the same domain criteria at each hop (maximum three hops); all path entries must be readable. No relation direction, relation type or implicit hierarchy is invented. Negative conditions test the absence of readable matching neighbors. Module and tag selection and multi-peer conditions reuse the existing extensions; an exclusion is a NOT EXISTS condition, not a row-local NOT IN on an arbitrary neighbor.

The existing type, module and structural tag extensions normalize both operands of identifier comparisons to the same UTF-8 character set and default collation. Metadata-key comparisons use the same expression helper. This corrects an inconsistency with the already normalized typed `where` comparisons; it applies to both the existing `getEntries()` consumers and the bounded read methods. No stored identifiers, access grants, table layout or connection settings are changed. See `test/Search/SearchCollationRegression.sql` for the native server collation regression; the synthetic SQLite fixture alone cannot prove database-server collation behavior.

`searchReadEntries` accepts projection sections `data`, `system_tags`, `metadata`, `access`, up to three order fields, limit 1..100 and a nonnegative offset. It returns `items`, `total` (optional exact count before pagination, null if not requested), `limit`, `offset`, `has_more`, `next_offset`. The final ordering uses the native ID as a stable tiebreaker; offset pagination does not guarantee a transaction snapshot during concurrent changes. Each entry has `entry_id` (integer), `entry_uuid` (uppercase 32-digit hex), type, name, archive, dellock, created, changed, etag and nullable projection sections. Unrequested sections are null when using the existing section selection. An optional final `fields` parameter selects an exact projection instead: `[]` returns only `entry_id`, `entry_uuid` and `type`; `['name', 'data.country', 'metadata.rating']` returns the identities and only the specified top-level fields or object keys. Set `include=[]` when using `fields`. Requested payload and metadata keys absent or unavailable on a particular row are null. Unknown typed fields are rejected against the installed readable schema. Whole sections and individual fields of the same section cannot be mixed. `LoadDataExtension` and `LoadMetadataExtension` load selected columns and keys rather than downloading all values and discarding them at the tool boundary. The original `IEntityDataService::getEntries()` options and native response shape remain unchanged by the projection option. Dynamic object fields use their native schema. `countReadEntries` counts distinct readable entries using the same selection; `aggregateReadEntries` supports count, sum, min, max and avg over validated numeric fields, up to two grouping fields, month buckets or a single system_tag/metadata_key count grouping. Catalog services use existing registered types/modules/scopes and system tag definitions, together with actual authorized entry counts. Schema definitions are not evidence of access to matching entries.

Known secret fields and metadata keys are excluded from the bounded read surface, including nested recognized secret keys. This is not a scanner for arbitrary secrets placed in free text or unrecognized keys. Technical file paths are not returned. File content uses the existing file service and storage provider; bounded reads check the size before and after loading. Existing mutation, native authorization and internal inventory contracts remain separate. No migration or new table is required. Run `php plugin/MissionBayXrm/test/Integration/XrmReadSmoke.php`, `python3 plugin/Memora/test/Search/search_query_fixture.py` and `php plugin/Memora/test/Service/MemoraSearchIndexSmoke.php` from the XRM root. The query fixtures compile the production query AST using DataHawk and execute against a synthetic SQLite database with translations of MySQL functions; verify actual MySQL/MariaDB semantics, query plans, access withdrawal and workload on the target installation before production acceptance.

## Native write transaction and schema capability

The existing `MemoraEntityDataService` also implements `IMemoraEntryWriteService`. It exposes registered writable typed field descriptions and an existing-entry lock/transaction scope for trusted server-side consumers. The Memora adapter delegates to the existing DataHawk transaction executor; there is no second persistence path. Base entry creation, typed writes, native tags, relation changes, grants and normal data changes now participate in the same outer transaction. Native changed-entry notifications run after successful commit. Related entry identities are included in the write scope. The native `changed` handling and ETag generation remain unchanged; no triggers or migration are required.

The existing create/module resolver supplies required structural tags. A trusted consumer may request `existing_tags_only` to disallow introducing unknown tags; ordinary native tag creation semantics remain available to existing consumers. Writable field discovery uses the registered table schema and excludes system-managed, sensitive and storage-managed fields; unsupported custom native primary key layouts are rejected. There is no separate structure catalog. Existing delete locks are not bypassed.

Native creation requires the verified current native user identity (positive user ID greater than the reserved public user ID 1); a login is not guessed or substituted. Comment writes remain in `MemoraActivityService` using the existing DataHawk-backed table service, and now require native entry edit permission. The native current actor supplies authorship. Parent/reply references must belong to the same entry; comments with replies cannot be deleted until their replies have been removed. Edit permission, not a new comment-specific role, governs editing and deletion. The agent resource restricts personal entry data mutations to a readable entry and the current native user; the existing trusted native service retains its explicit user ID parameter. Direct entry grants remain under the existing authorization administration service and its native ownership constraints. Verify existing API clients against these intentional checks.

Native file creation/replacement/deletion joins the existing write transaction. The native file service restores the previous bytes or removes newly created bytes on ordinary transaction rollback, using the existing storage owner. Replacement invalidates old derived inline text/preview. This is not a guarantee of crash-atomicity across the database and filesystem; an uncertain commit or restoration failure requires inspection before retry. Native delete behavior still relies on the deployed referential constraints. Existing source/data and derived index maintenance rules continue to apply. No trigger, separate approval database, or alternate native identity is introduced.

The locally tested XRM write fixture executes actual DataHawk query compilation, the Memora native write services, native authorization and configured MissionBay tool guards. Its SQL database is synthetic SQLite with MySQL SQL translation (row-lock syntax is checked but not executed); MySQL/InnoDB transaction isolation, foreign keys, locks, concurrency, storage failure behavior and consuming applications need controlled deployment verification. Custom Memora query adapters must implement the DataHawk transaction contract.

## Native structure administration

`IMemoraStructureService` is an alias of the existing `IEntityStructureService` implementation, `MemoraStructureService`. It owns the native type, scope, module and structural tag definitions and their assignments. Structural methods of `MemoraTagService` delegate to this same owner; its entry-tag operations continue to use the entity service. The ResourceFoundation interfaces and existing structure/tag microservice operations, credentials and forwarding contracts are unchanged. The low-level primitives are trusted server-side operations with the existing caller authorization responsibility; the new agent-facing combined operations are not added to legacy microservice routes.

`IMemoraStructureAdministrationService`, implemented by `MemoraStructureAdministrationService`, composes these native methods for an explicitly authorized `base3` `system/admin` decision and a verified current native user. This new combined capability has no separate persistence, ACL, user mapping, or DML implementation. The primitive structure service remains independent of the authorization multiplexer, because the latter already depends on the native entry data service. No global administrative content-read permission is introduced.

The administration service supports creation, partial changes and deletion of scopes, modules and structural tag definitions, registration and correction of unused prepared content types, localized type descriptions, native structural diagnosis, and before/after impact calculation. Native identifiers are stable. Deletion of a scope or module removes its own definition and structural assignments only. A tag still used by any entry or module cannot be removed. A reserved or referenced type cannot be deregistered or technically remapped. Removing the last assignment of an implicit tag without a description or actual usage does not delete a separately stored tag definition; an update that would implicitly erase that tag identity is rejected. Define its description explicitly if the identifier is to remain. Tag-only diagnosis includes a count of used names lacking an explicit definition/assignment without exposing hidden-only tag names. Existing native read catalogues can discover readable tag usage. Empty definitions and overlapping modules are advisory findings, not new prohibitions. Optional overlap analysis performs pairwise native counts; request a targeted scope/area for larger catalogues.

Module membership reuses `EntryQueryExpression::moduleCondition` in the existing `FilterByModuleExtension`: the native type condition, if specified, and ALL required system tags. Extra status or workflow tags are permitted and do not exclude an entry. Defining a new tag or assigning it to a scope does not add a required module tag or modify any entry. An existing tag that occurs only on entries can be described through the update operation; it is not treated as an entirely new identifier. Existing `single` values and their native meaning are preserved. No new cardinality rule is applied.

The impact service streams exact native membership sets by ID using the same module predicate, including private and archived entries, and computes counts before/after, gained and lost. Only the aggregate counts and native definition/assignment data leave the service, not entry IDs or payloads. Scope impacts report affected structural assignments; entry membership counts are null where not applicable. The snapshot fingerprint binds the exact actor, arguments, current/proposed definitions, native dependency definitions and membership identities, including same-count membership swaps. It is not a new persisted revision and does not change ETag behavior. A prepared fingerprint alone is not permission. Commit rechecks current native authority and the exact plan before writing and verifies the resulting native definition before commit. Unknown external application references cannot be inferred from these tables; deletion previews warn accordingly. No automatic structure rename, payload migration, bulk reclassification or direct vector mutation occurs.

### Native catalogue and entry transactions

Existing `MemoraEntityDataService::withWriteTransaction` takes shared locks on the actual native `systype` definition rows in ascending ID order before existing entry-row locks. Native structure primitives and combined structure operations take exclusive locks on those same definition rows using the existing DataHawk transaction. This preserves a single native lock boundary for participating Memora writes, including existing structure/tag consumers, and lets independent content writes share the catalogue locks. The impact preview takes the exclusive catalogue lock only for its native read transaction, never while awaiting approval. A combined mutation rechecks its state under the exclusive lock and rolls back all native operations on failure. No lock table, new state store, ETag generator, trigger or additional authorization system is introduced.

The lock strategy is deliberately catalogue-wide; large scans may delay entry writes. The local SQLite bridge verifies SQL generation and functional transaction/rollback behavior only. Real InnoDB concurrency and representative application throughput must be checked before activation. In particular, the supplied legacy `Core/Xrm/Base3/Base3Xrm.php` has direct SQL entry/tag writes outside these Memora transactions. Those paths and externally issued SQL do not participate in this boundary and are not changed by the structure patch. Verify whether they are active. Do not enable concurrent structure administration with such writers until their native ownership/integration has been settled. Do not infer cross-client atomicity from the synthetic tests.

### Technical type registration

A candidate must be an unregistered native `base3system_entry<alias>` schema with category `data`, domain `xrm`, required integer `id` and the registered ID join to `sysentry.id`. Preparation checks the actual table and all registered columns with the existing query executor and requires an empty payload table. The registered schema and installed native DDL must have been prepared and verified through the normal development/migration process; the query probe does not establish all physical keys, constraints or column types. System tables, arbitrary mappings, unknown schemas, reused payload tables and occupied types are not permitted. This tool cannot create, alter or drop physical tables or edit JSON schema files. The added `local/Schema/syslang.json` describes the existing native language table (`id`, `short`) already used by the Core usermanager; it creates no database table. Localized type descriptions use its actual language IDs. No database migration or index reset is included.

Local verification uses the shared native XRM integration fixture: `php plugin/MissionBayXrm/test/Integration/XrmStructureSmoke.php`. The fixture tests the same Memora services, DataHawk compiler/executor, native structure and tag microservice forwarding, existing Read/Write tools, existing commit guard and program interpreter. Its native authorization double represents a verified decision but is not a live HMAC or UI test. All ordinary entry access rules remain in force.

## Native account privacy (5.1.2)

The classmap discovers `MemoraAccountPrivacyProvider`. It uses
`MemoraAccountService` and the existing transactional Memora/DataHawk query path.
It participates only when the selected native usermanager is Base3SystemUsermanager.
See PRIVACY.md for retained data and the limits of account anonymization.

The scoped native account anonymization result is COMPLETE only after
the same account row, retired mode and non-authenticating password marker
have been verified. A retry of an already verified retired account does
not write a new row or delete related data.

## Connection-local search index lock

The existing search indexing batch runs under IDatabase::withConnectionScope(). The MySQL advisory lock cannot be carried across an automatic reconnect. A lost connection aborts the batch; existing cursor and transactional recovery rules remain in force. External database implementations must support actual connection pinning.


## Undirected allocation delta correctness (5.1.3)

The native update extension now compares both stored orientations in the
existing Memora write transaction before inserting missing peer pairs.
It uses a current locking read on the allocation table after the existing
entry locks and source edit check. Repeated additions of either orientation
do not create a second row or rewrite an existing allocation ID. If the
native lookup fails, the update fails; it cannot report absence. Existing
remove operations still match either orientation. Explicit remove-then-add
and full replacement retain their previous semantics.

The live XRM schema has an ordered unique key on (entry_id_1, entry_id_2),
not an undirected uniqueness constraint. The legacy database contains
reverse-oriented pairs, existing duplicates and self allocations. No
bulk normalization, merging, deletion or schema migration is performed
as part of this release, since allocation IDs can have associated data.
An existing duplicate pair is left intact unless explicitly removed.
New Memora allocations are written in canonical orientation. Existing
Memora row locks serialize native writes involving the same entry;
the still-active legacy writers do not necessarily share the same lock
protocol. The change is not a database-wide guarantee against concurrent
legacy writes. No change to native source edit authorization, credentials,
or grants is introduced.

The stored `connections` counter is legacy and is not maintained by
the Memora relation delta. Do not rely on it for counts. Its eventual
removal requires a separate review of remaining consumers and a
versioned schema change; this release neither changes its values nor
drops the column.

Verification: run `php plugin/MissionBayXrm/test/Integration/XrmWriteSmoke.php`
from the XRM application root with the matching MissionBayXrm fixture.
It checks native compiled SQL for existing forward/reverse relationships,
duplicate requests, preservation of row IDs, removal in both orientations,
read failure, rollback and edit denial using a synthetic database. The
SQLite fixture does not establish actual InnoDB lock behavior, concurrency
with Oldservice or production access. In particular, test concurrent
native additions in a disposable InnoDB copy before migration of Manager
relation writes. No public test endpoint or new storage is introduced.

## Native entity pages (5.1.4)

Implements ResourceFoundation 5.1.0 `IEntityDataService::getEntriesPage`
using the ordinary Memora selection, the existing query extensions and
DataHawk connection/transaction behavior. The active profile is applied
once; the same built query supplies both the distinct native ID count and
the bounded page, excluding pagination and projection from the count. The
existing bounded agent read count uses the same native count implementation.
No unbounded entity fetch, secondary search index or alternate ACL path is
introduced. Page limits are integers 1..100 (default 50); offset 0..10000000
(default 0). The native ID is the final order tiebreaker. Inconsistent or
unavailable page results fail explicitly. Snapshot behavior during
concurrent changes is subject to the configured native database isolation.

`loadtypename` requests the localized native type-description name from
`base3system_systypedesc` through the existing name projection. It uses
the trusted native user's current language, then the native default
language, and returns null for a missing description instead of inventing
an alias as a label. The current language lookup is shared with entry name
loading. The existing `loadtype` alias projection is unchanged.

Run the existing native integration fixtures:

```sh
php plugin/MissionBayXrm/test/Integration/NativeEntryPageSmoke.php
php plugin/MissionBayXrm/test/Integration/XrmReadSmoke.php
php plugin/Memora/test/Search/SearchQueryCompilerSmoke.php
```

The page smoke uses real DataHawk SQL compilation over the synthetic
integration database: native group access, archive/profile/search filters,
duplicate reverse allocations, localized names, three-page traversal,
withdrawal, and failed/absent query extensions. Native live concurrency
and database query plans are deployment checks.

## Native entry activity read authorization (5.1.5)

The existing MemoraActivityService requires an explicit ALLOW from the
native XRM entry/view authority before reading an entry's logs or
comments. Both methods use the existing actor identity and entry
resource; query options do not select a different actor. In particular,
a denied or indeterminate decision is not an empty activity list and
must not reach the activity tables. An authorized empty result and a
database failure remain distinct. The same check applies on every call,
including subsequent calls after permission withdrawal.

No new permission, interface, microservice, query schema, storage, timer
or identity mapping is introduced. Existing comment mutation rules and
native change-log creation are unchanged. This step does not migrate
Manager activity dialogs or change the separately existing addLog method.

Run the MemoraActivityServiceTest and MissionBayXrm native read/write
smokes. The write smoke uses synthetic actor changes and native access
rows to exercise owner, visitor, unrelated user and revocation behavior.

## Native activity author projection (5.1.6)

Both existing activity reads accept `['loadfullname' => true]` after
the native entry/view decision. The result adds only the current stored
author fullname, nullable when the author record is absent. The native
schema's optional join preserves historical activity without author
accounts. Default row fields, parent filtering and limits are retained.
Datetime and row ID determine order, both reversed with `reverse`.
No extra user-directory request, grant, schema change or write is needed.

This release uses ResourceFoundation 5.1.1. Verify the unit test and
MissionBayXrm native write smoke before rolling out consumers.

## Bounded native activity summary (5.1.7)

`MemoraActivityService::getActivitySummary` implements ResourceFoundation
5.1.2 using the same native entry/view decision as activity lists. It reuses
`readActivityRows` with the native entry predicate, a `new` action filter,
and a non-`read` action filter respectively. Each log query selects only
`datetime` and the nullable `fullname`, orders by datetime and log ID and
limits to one row. The count query counts all comment IDs for that entry,
including replies, without selecting their bodies or joining users. A
missing creation or change log is null; base entry timestamps are not
substituted. Any unconfirmed database query fails the whole result. No
schema, data mutation, additional audit writer or credential grant is added.
The three reads are not a transactional snapshot; concurrent native changes
may appear in a later refresh.

The supplied live XRM definition of `base3system_syslog` declares the
`entry_log (entry_id)` index and `action` as a non-null SET containing
new, change, rename, del, archive, unarchive and read. The supplied
`base3system_syscomment` definition has `entry_comment (entry_id)` and
nullable parent_id. Both predicates can therefore use an existing entry
index. No index migration is included; inspect the actual execution plan
and response latency on representative entries before the consumer rollout.

Run `test/Service/MemoraActivityServiceTest.php` and the existing MissionBayXrm
native read/write smokes. The synthetic write fixture exercises the actual
DataHawk query compiler, missing authors, equal timestamps, ignored reads,
authorization and its withdrawal, count changes and query failures.

## Native account address correction

Rectification of a changed email and anonymization clear the native verification timestamp in the same account write. Pending registrations can be anonymized. The Core native account migration owns the column.

## Native factor erasure

Anonymizing the native account clears account_security in the same row transaction as the native identity and password invalidation. The public account projection is unchanged. This depends on Core native schema migration 003.

## ResourceFoundation capability composition

The existing entity, structure, role and authorization administration services
also bind the corresponding IEntity capabilities from ResourceFoundation.
Legacy IMemora contracts remain usable and extend the same shared contracts.
There is no second implementation, query pipeline or schema. The shared field
policy is used for both SQL key rejection and in-process redaction. The original
Memora event remains the one emitted event and extends EntryChangedEvent with
source system xrm; existing Memora event subscribers continue to receive it.
This module is installed on the native XRM backend, not on a remote consumer
merely to satisfy MissionBayXrm dependencies.

## CRM Settings entry administration

Memora contributes the CRM main Settings tab and its first Entries
subtab through the existing ClientStack classmap-discovered UI. The
ModularGrid list retrieves bounded native pages from the DI
`IEntityDataService`, uses the native active profile and authorization,
and offers search, filters, sorting, expandable fullscreen details,
selection, JSON/CSV/clipboard transfer, editing, creating, duplicating,
connecting, comments, archive/unarchive and deletion where applicable.
No parallel list, authorization layer or storage is introduced.

See [CRM settings](docs/crm-settings.md) for exact operation scope,
dependencies, installation and the required verification. Generic
creation/duplication does not include physical file content or copy
native permissions and relations.

### Optional entry metadata definitions

`MetadataTypeCatalog` discovers `IEntityMetadataType` implementations through IClassMap.
The native create and update metadata extensions validate registered values and effective
entry type/tags before writing. Registered strings use plain text, including numeric external identifiers. Other scalars
use their JSON scalar representation; objects and arrays use JSON. Existing unregistered values
retain their native encoding and decoding. The existing per-entry transactional write
pipeline handles concurrent writes; unrelated keys are not replaced by set/remove operations.
No schema migration is necessary. A registered but no longer applicable value is not
automatically deleted; it can be removed with the existing metadata removal operation.
Metadata reads and type discovery require native view permission.
