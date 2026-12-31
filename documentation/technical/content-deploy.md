# Content deploy (export and import)

The 2027 refresh changed pages, blocks and programs on a local copy of the site. These 2 drush commands in picc_ext carry that content to prod (refresh H16). They work by UUID because ids differ between sites.

The content session keeps the manifest (the list of entities and fields to carry) outside the repo. The deploy checklist gives the prod steps and the owner account. Neither belongs in this repo, which is public.

## What's done so far

All 3 review sets are built:

1. Nodes, blocks and products, with translations, the conflict check, the owner and the type guard. Done.
2. Media, files and focal point crops. Done.
3. Menu links, path aliases and redirects. Built, in review.

Don't run the import with `--apply` on any site until set 3 is committed and a dry run on dev is clean.

## Manifest

The manifest is YAML:
- `fields`: the allow-listed fields, keyed by type and bundle, for example `node.page: [body, field_banner, …]`. Every bundle in the manifest needs a list.
- `entities`: the UUIDs to carry, by section.
  - `node`, `block_content` and `commerce_product`: the label and status in every translation, plus the bundle's fields.
  - `node_status_only`: the label and status of each translation, and no fields.
  - `media`: the media that changed locally. Every other media the content uses is added on its own, so it doesn't have to be listed. Media have revisions, so every carried media gets the conflict check, the added ones too. A media nobody listed whose alt text or name was edited on prod after the copy stops the run, like any conflict.
  - `menu_link_content`: menu links, with the fields in `fields.menu_link_content`, for example `[title, link, parent, weight, enabled, menu_name]`.
  - `redirect`: redirects. They have no field list: the export always carries the source, query, language, status code, enabled and target.
  - `replaced_aliases`: old aliases that prod still has and the local site doesn't, for example a French alias content changed. Each entry has the alias's `uuid`, the local `path` (`/node/137`), the `alias` and the `langcode`. The import deletes them on prod, so they don't shadow a redirect from the old alias.
- `path` in a bundle's field list carries its aliases (below). Pathauto must be off for every entity that carries `path`: untick "Generate automatic URL alias" and save, in every translation.
- `fields` needs a list for each media bundle the content uses, for example `media.image: [name, field_media_image]` and `media.remote_video: [name, field_media_oembed_video]`. The export stops on a media bundle with no list.
- `created_by_script: true` on an entry: a script made it on the target, so the import skips its conflict check (products 36 to 38).
- `accept_target_revision: {rev: 399, time: '2026-12-16T20:14:43-05:00'}` on an entry: the target has a revision made after the copy that a person has checked, and the local copy should replace it. Give the target's current revision id and its time, with the offset. The export stops when rev or time is missing, when the time has no offset, when the type has no revisions, and when the revision is a local one.

## Export (local)

```
drush picc-ext:content-export --manifest=/path/2027-content-manifest.yml --out=/var/www/html/deploy-exports/2027
```

It writes `content.json` to the folder, and the bytes of each file to `files/<file uuid>/<name>`, where the name is the last part of the file's uri (it can differ from the file's filename field). It checks each copy's sha256 against the record. The export holds unpublished pages, and the repo is public. So the folder must be outside the repo, or in a folder git ignores outside `html/`. Use `deploy-exports/` at the repo root: `.gitignore` lists it, and it's never served. The command checks with `git check-ignore` before creating anything, and refuses any other folder in the repo. On the prod server, put the copy outside the web root, never under `html/`. After the prod run, delete both: the local export and the copy on the server.

For each entity in the manifest it writes:
- the label and status in every translation, and the allow-listed fields
- the revision history as `[revision id, revision time]` pairs, for the import's conflict check (none for products, which have no revisions)
- media: every media the content uses, in every translation (the alt text is per language). The thumbnail isn't carried: the media makes it again from its file.
- a record for each file those media use: UUID, uri, name, type, size and sha256. Only `public://` files.
- a record for each crop on those files (the focal point): UUID, type, file UUID, x, y, width, height and its revision history
- a report line with the file count and total size, for example "34 files, 57.92 MB."
- aliases, for each entity with `path` in its field list: every live alias of its path in each language, oldest first, as `{uuid, alias}`. The newest is the one the page shows. A language-neutral alias stops the export. The record also gets `pathauto`, the entity's pathauto state.
- redirects: UUID, source path and query, language, status code, enabled, and the target as a link
- replaced aliases: each entry with the UUID of the entity its path belongs to locally
- a menu link's parent, when it's another content link (`menu_link_content:UUID`), is added to the references
- `required`: every entity the content points at that isn't in the export: body links and embeds with `data-entity-uuid`, block embeds (`block_content:UUID` in the body), reference fields, and `entity:` links and `internal:/node/N`, `/product/N`, `/media/N` and `/block/N` links

References are written as UUIDs (`FieldCodec`). A link like `entity:node/159` becomes `entity:node/{id}` plus the target's UUID. A webform reference stays a machine name.

The export stops when the manifest names a type it doesn't carry, a bundle with no field list, a UUID that isn't on the local site, a field the bundle doesn't have, a computed field (such as `metatag`), or a Layout Builder override. It also stops when a link field points at an entity that doesn't exist, when the content uses a media bundle with no field list, when a file isn't `public://` or has `..` in its uri, when a file has no bytes on the local site, and when a copied file's sha256 doesn't match its record. It lists body links to `/node/N` or `/product/N` that have no UUID, because they break when the id differs.

## Import (prod, once)

```
drush picc-ext:content-import --file=/path/content.json
drush picc-ext:content-import --file=/path/content.json --owner=NAME --apply
```

Without `--apply` it only lists what it would do. Give `--owner` on the dry run too: it says whether the account exists, even when something is refused, so you find a typo early. It plans everything first, and it saves nothing when any of these is true:
- the export names a type it never writes (anything but file, crop, media, node, block_content, commerce_product, menu_link_content and redirect)
- a new remote video (media `remote_video` that isn't on the target). Its oEmbed thumbnail would be fetched inside the transaction, and a rollback wouldn't remove the file. Add it on the target by hand first. Existing ones are fine.
- an entity's `pathauto` isn't 0 ("pathauto makes its alias locally")
- an alias problem, a redirect problem or a menu link problem (below)
- a product isn't on the target ("Run the product scripts first"). It never creates a product.
- an entity is in the target's Trash
- a referenced UUID is neither in the export nor on the target. One in the target's Trash counts as missing.
- a reference to a type the import can't look up (it looks up the types it writes, and taxonomy_term)
- a file clashes: its UUID is here with another uri or other bytes, its uri belongs to another file, or other bytes are already at its uri. Or its bytes are missing from the export folder, or don't match the export's sha256. It only writes `public://` uris, with no `..`.
- a file entity is here at the same uri, but its bytes are missing ("Restore them by hand")
- a new crop's file already has a crop of the same type here (it would get 2 focal points)
- a crop's file isn't in the export
- an entity changed on the target since the local copy (a conflict)
- an entity fails validation, for example a banner button that links to a heading the page no longer has. The plan validates each entity as the `--owner` account would save it, so text formats are checked as a real editor's. Only the fields the import sets are checked. Without `--owner` there's no validation, and the report's first line says "No --owner: validation skipped." Give `--owner` on the dry run.
- `--apply` without maintenance mode, or without an `--owner` that exists

Conflict check: the target's current revision must be one of the export's history pairs. A revision made only on the target can share an id with a local one, but not its time. On a conflict, the report names the entity, the fields and the 2 revisions: reconcile by hand, export again and rerun. There's no `--force`. Products have no revisions, so the report lists each product field that differs, per language, with the old and new values cut short. Read those before `--apply`. Entities marked `created_by_script` in the manifest skip the check.

With `accept_target_revision`, the target's current revision may also be the one the manifest names, with the same id and time. The dry run says so ("the local copy replaces revision 399 of … here, which the manifest accepts"). The local copy then replaces that revision and any earlier target-only ones. Any other target revision is still a conflict, and the refusal names the revision the manifest accepts. A target that's still at a local revision gets the line "accept_target_revision isn't needed", and the run goes on.

Files: a file is unchanged when the target has its UUID at the same uri with the same bytes. The command passes the export folder (the folder of `--file`) to the import, which reads the bytes from it. The dry run gives the number and total size of the files it would write. Crops get the same conflict check as pages. Their revision time is in `revision_timestamp`, since crop has no `revision_created`.

Values are compared first, so an unchanged entity is skipped, and a second run says "Nothing to change." The stored `href` of a link with `data-entity-uuid` isn't compared. It can hold a local node id, and core's `entity_links` filter (on in Full HTML) rebuilds the href from the UUID when the text is shown, keeping the query and the fragment. Basic HTML's Linkit filter does the same.

With `--apply` it first writes each new file's bytes to its uri (never over an existing file) and checks the sha256 again. Bytes already at the uri with the right sha256, left by a run that stopped part way, are reused. Then it saves everything in 1 database transaction, in the order files, crops, media, then the rest. If anything fails before the commit, it deletes exactly the files this run wrote, never reused ones. New files are permanent and belong to `--owner`. A new crop is set on its file's id on the target, and new media belong to `--owner`. Links to entities created in the same run are set in a 2nd pass, in the same transaction and on the same revision. Each entity gets 1 new revision with the log "Refresh content deploy", and the revision user is `--owner`. New pages and new translations belong to `--owner`. Blocks have no owner, so a new block gets the account only as its revision user. Updates keep their owner. The owner's name is never written to the report, the log or the export.

It never saves, deletes or changes anything outside its allow-list. It never writes: orders, order items, variations, stock, profiles and users. Saving a product makes Commerce load its variations, but nothing saves them. The only deletes are:
- the replaced aliases the export lists. Trash is on for aliases on prod, so these go to the Trash. A person can restore them for 30 days, until the Trash purges them.
- redirects the redirect module deletes when the run adds or changes an alias: it removes any redirect from the new alias, in that language, for good. The dry run lists each one ("Delete redirect /x (fr) -> … : the new alias replaces it").

### Aliases

Aliases are written as path_alias entities by UUID, never through the entity's `path` field. Setting the path field would rewrite whichever alias row the page shows, which on prod can be the old row. Every entity that carries `path` is saved with pathauto off, so pathauto never makes its own alias. A new entity always gets pathauto off. An existing one gets it turned off when its state on the target isn't 0 ("turn pathauto off"). If that's the only change, the save makes no new revision.

For each language, the import pairs each alias on the target with one in the export, by UUID and then by text:
- a pair with the same text is unchanged
- a pair with other text is updated ("update alias /old to /new (fr)")
- an export alias with no pair is created with the export's UUID
- a replaced alias is deleted ("delete alias /regates-2026 (fr) for /node/137, replaced by /regates-et-resultats")
- a product the scripts made on the target (`created_by_script`) has 1 alias the export doesn't know. That row takes the export's alias ("update alias UUID from /x to /y (script-made product)").

It refuses:
- an alias on the target that isn't in the export or `replaced_aliases`. Old aliases that still work on both sides are kept.
- 2 or more unknown aliases on a script-made product, in 1 language
- a language-neutral alias on the path
- a run where the newest alias on the target wouldn't be the export's newest, since that's the one the page shows
- an alias that another path already has in that language, unless this run deletes that row or updates it to other text
- an alias UUID that's in the target's Trash, or that's another alias on the target
- a replaced alias whose UUID is on the target with other text. A replaced alias that's already gone is fine.

A same-site dry run (local against local) refuses a replaced alias that was renamed in place locally, for example the spring sprint's `35c15524…`, which is `/program/sprint-de-printemps-2026` here and `/program/sprint-de-printemps` on prod. That's expected, not a failure. Only a target with prod's rows passes.

An updated alias frees its old text: a redirect from the old text counts as from no live alias, and another path may take the old text in the same run.

Each alias change also goes through the redirect module (auto redirect is on): a changed alias makes a redirect from the old one, unless an enabled one is already there (in that language or language-neutral), and a new alias deletes redirects from itself. The dry run lists both. The report ends "N alias writes." and, with `--apply`, "Saved N entities and M alias writes."

### Redirects

A redirect is found by UUID and updated when its source, query, language, status code, enabled or target differs. Not found by UUID, it's looked up by its source and language:
- same target and status code: "already here as UUID", nothing to do
- another target or status code: refused, reconcile by hand
- the same as a redirect the run's alias changes make: "the alias change makes it", nothing to do
- a redirect the alias change makes, to another target or with another status code: refused, reconcile by hand

A redirect whose source is still a live alias on the target is refused, since it would never fire. List the alias in `replaced_aliases`. Just before each new redirect is saved, the import checks again by source and language, and a clash fails the run (rollback).

### Menu links

Menu links get the usual conflict check, log and revision user (they have no owner). Parents are saved before children. A link's `menu_name` must be a menu on the target, and a static parent (not a content link) must be a menu link on the target. A content parent must be in the export or on the target, like any reference.

### Order

First the replaced aliases of entities the export doesn't carry, so the exported entities can take their text. Then files, crops, media, nodes, blocks, products, menu links and redirects. Each entity's alias writes follow its save. An entity that takes the old text of another exported entity's alias update is still refused when it comes first in the order: reconcile by hand.

## Tests

Kernel `ContentDeployTest` (picc_ext), with the `picc_ext_deploy_test` module, which records every entity save and delete:
- round trip in 2 languages: the dry run writes nothing, a body href with another node id isn't a change, `--apply` needs maintenance mode, the banner link is remapped to the target's id by UUID, the French translation is created, the log and revision user, only nodes are saved, and a rerun says "Nothing to change"
- conflicts: a target revision with a local id but another time, and an edit made only on the target, are refused and nothing is saved. `created_by_script` skips the check.
- accept a target revision: the named revision is replaced by the local copy, the same id with another time is still a conflict, a later target edit is a conflict again, and a target at a local revision gets "isn't needed". The export reads the time quoted or unquoted, and stops on a time with no offset, a missing rev, and a local revision.
- owner: new pages and their French translations belong to the owner, a new block is created, the dry run reports the account, and the name isn't in the report, the export or the log. An owner that doesn't exist is refused.
- products: the field diff, only the product is saved, no row count changes for users, profiles, orders, order items, variations, products, stores or stock (locations, transactions, levels), and a missing product is refused, not created
- validation: a banner button that links to a missing heading is refused, and the matching heading lets it through
- export folder: refused in the repo, in `html/` and with `..`, allowed in `deploy-exports/` and outside the repo
- refusals: a type outside the allow-list, a missing reference, and a manifest section the export doesn't carry

Kernel `ContentDeployMediaTest` (set 2):
- round trip: a page's media in English and French, with its file and focal point. The dry run reports the file count and size and writes no file, bytes, crop or media. `--apply` gives the file the same uri and bytes, permanent, owned by the owner, with a file_usage row from the media. The crop is on the new file id, the media has its alt text in both languages, and the page uses the media's new id. Only files, crops, media and nodes are saved, and a rerun says "Nothing to change."
- rollback: a failure in the transaction leaves no file entity, no bytes, no crop and no media. Bytes left by an earlier run are reused, and kept when a run fails.
- file refusals: other bytes under the same UUID, a uri that belongs to another file, other bytes at the uri, corrupt or missing bytes in the export folder, and a uri that isn't `public://` or has `..`
- crops: a crop that changed on the target (the same revision id with another time) is a conflict. A crop still at the copied revision is updated. A 2nd focal point on the same file is refused.
- a new remote video is refused

Kernel `ContentDeployAliasTest` (set 3), with Trash on for aliases as on the site:
- the node 137 shape: the old French alias is prod's only row, and a redirect from the new alias goes elsewhere. The dry run lists the alias delete, the alias create, the predicted redirect delete and the new redirect. Without `replaced_aliases` the old row is refused. `--apply` writes only aliases and redirects, hard-deletes only the predicted redirect, the old alias goes to the Trash and no longer resolves, the redirect fires from it, and a rerun says "Nothing to change."
- the product 8 shape: the old alias is newer than the one that stays. It's deleted and the kept row (same id and UUID) is what the page shows.
- 2 aliases on both sides is no change, and the older still resolves. A newer alias only on the target is refused.
- a new page gets only the export's alias, with its UUID, and pathauto stays off though a pattern matches. A record with pathauto on is refused.
- a script-made product: its 1 alias takes the export's, pathauto is turned off, and the old alias gets a redirect. 2 unknown aliases are refused.
- a link to a page created in the same run: the 2nd-pass save keeps the alias writes
- redirects: an update by UUID, "already here" by source, a clash refused, and a redirect from a live alias refused
- menu links: a parent and child saved in order with the link remapped, and an unknown menu or static parent refused
- the node 122 shape: the alias row is renamed in place locally. The update frees the old text, the export's redirect from it is "the alias change makes it", one to another page is refused, and a rerun says "Nothing to change."
- the product 18 shape: an entity not in the export holds the alias the exported page needs. Its replaced alias is deleted first, the page takes the alias, and no node is saved. A same-site run refuses the entry, as the row was renamed in place.

Kernel `ContentDeployTrashTest`: a page in the target's Trash is refused, not created again. It's its own class because with Trash on, the deletes in `ContentDeployTest` would only be soft deletes.
