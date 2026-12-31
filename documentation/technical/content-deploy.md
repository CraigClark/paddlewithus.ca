# Content deploy (export and import)

The 2027 refresh changed pages, blocks and programs on a local copy of the site. These 2 drush commands in picc_ext carry that content to prod (refresh H16). They work by UUID because ids differ between sites.

The content session keeps the manifest (the list of entities and fields to carry) outside the repo. The deploy checklist gives the prod steps and the owner account. Neither belongs in this repo, which is public.

## What's done so far

This is review set 1 of 3:

1. Nodes, blocks and products, with translations, the conflict check, the owner and the type guard. Done.
2. Media, files and focal point crops. Not done: the export lists `media` as "left for a later review set", and the import refuses a media reference that isn't already on the target.
3. Menu links, path aliases and redirects. Not done. The `path` field is skipped for now.

Don't run the import with `--apply` on any site until set 3 is in. Saving a page without its `path` lets pathauto make a new alias, and redirect can then add redirects from the old one.

## Manifest

The manifest is YAML:
- `fields`: the allow-listed fields, keyed by type and bundle, for example `node.page: [body, field_banner, …]`. Every bundle in the manifest needs a list.
- `entities`: the UUIDs to carry, by section.
  - `node`, `block_content` and `commerce_product`: the label and status in every translation, plus the bundle's fields.
  - `node_status_only`: the label and status of each translation, and no fields.
  - `media`, `menu_link_content` and `redirect`: skipped until sets 2 and 3.
- `created_by_script: true` on an entry: a script made it on the target, so the import skips its conflict check (products 36 to 38).

## Export (local)

```
drush picc-ext:content-export --manifest=/path/2027-content-manifest.yml --out=/var/www/html/deploy-exports/2027
```

It writes `content.json` to the folder. The export holds unpublished pages, and the repo is public. So the folder must be outside the repo, or in a folder git ignores outside `html/`. Use `deploy-exports/` at the repo root: `.gitignore` lists it, and it's never served. The command checks with `git check-ignore` before creating anything, and refuses any other folder in the repo. On the prod server, put the copy outside the web root, never under `html/`. After the prod run, delete both: the local export and the copy on the server.

For each entity in the manifest it writes:
- the label and status in every translation, and the allow-listed fields
- the revision history as `[revision id, revision time]` pairs, for the import's conflict check (none for products, which have no revisions)
- `required`: every entity the content points at that isn't in the export: body links and embeds with `data-entity-uuid`, block embeds (`block_content:UUID` in the body), reference fields, and `entity:` links and `internal:/node/N`, `/product/N`, `/media/N` and `/block/N` links

References are written as UUIDs (`FieldCodec`). A link like `entity:node/159` becomes `entity:node/{id}` plus the target's UUID. A webform reference stays a machine name.

The export stops when the manifest names a type it doesn't carry, a bundle with no field list, a UUID that isn't on the local site, a field the bundle doesn't have, a computed field (such as `metatag`), or a Layout Builder override. It also stops when a link field points at an entity that doesn't exist. It lists body links to `/node/N` or `/product/N` that have no UUID, because they break when the id differs.

## Import (prod, once)

```
drush picc-ext:content-import --file=/path/content.json
drush picc-ext:content-import --file=/path/content.json --owner=NAME --apply
```

Without `--apply` it only lists what it would do. Give `--owner` on the dry run too: it says whether the account exists, even when something is refused, so you find a typo early. It plans everything first, and it saves nothing when any of these is true:
- the export names a type it never writes (anything but node, block_content and commerce_product)
- a product isn't on the target ("Run the product scripts first"). It never creates a product.
- an entity is in the target's Trash
- a referenced UUID is neither in the export nor on the target. One in the target's Trash counts as missing.
- a reference to a type the import can't look up (it looks up node, block_content, commerce_product, media, file and taxonomy_term)
- an entity changed on the target since the local copy (a conflict)
- an entity fails validation, for example a banner button that links to a heading the page no longer has. The plan validates each entity as the `--owner` account would save it, so text formats are checked as a real editor's. Only the fields the import sets are checked. Without `--owner` there's no validation, and the report's first line says "No --owner: validation skipped." Give `--owner` on the dry run.
- `--apply` without maintenance mode, or without an `--owner` that exists

Conflict check: the target's current revision must be one of the export's history pairs. A revision made only on the target can share an id with a local one, but not its time. On a conflict, the report names the entity, the fields and the 2 revisions: reconcile by hand, export again and rerun. There's no `--force`. Products have no revisions, so the report lists each product field that differs, per language, with the old and new values cut short. Read those before `--apply`. Entities marked `created_by_script` in the manifest skip the check.

Values are compared first, so an unchanged entity is skipped, and a second run says "Nothing to change." The stored `href` of a link with `data-entity-uuid` isn't compared. It can hold a local node id, and core's `entity_links` filter (on in Full HTML) rebuilds the href from the UUID when the text is shown, keeping the query and the fragment. Basic HTML's Linkit filter does the same.

With `--apply` it saves everything in 1 database transaction. Links to entities created in the same run are set in a 2nd pass, in the same transaction and on the same revision. Each entity gets 1 new revision with the log "Refresh content deploy", and the revision user is `--owner`. New pages and new translations belong to `--owner`. Blocks have no owner, so a new block gets the account only as its revision user. Updates keep their owner. The owner's name is never written to the report, the log or the export.

It never saves, deletes or changes anything outside its allow-list: orders, order items, variations, stock, profiles and users. Saving a product makes Commerce load its variations, but nothing saves them.

## Tests

Kernel `ContentDeployTest` (picc_ext), with the `picc_ext_deploy_test` module, which records every entity save and delete:
- round trip in 2 languages: the dry run writes nothing, a body href with another node id isn't a change, `--apply` needs maintenance mode, the banner link is remapped to the target's id by UUID, the French translation is created, the log and revision user, only nodes are saved, and a rerun says "Nothing to change"
- conflicts: a target revision with a local id but another time, and an edit made only on the target, are refused and nothing is saved. `created_by_script` skips the check.
- owner: new pages and their French translations belong to the owner, a new block is created, the dry run reports the account, and the name isn't in the report, the export or the log. An owner that doesn't exist is refused.
- products: the field diff, only the product is saved, no row count changes for users, profiles, orders, order items, variations, products, stores or stock (locations, transactions, levels), and a missing product is refused, not created
- validation: a banner button that links to a missing heading is refused, and the matching heading lets it through
- export folder: refused in the repo, in `html/` and with `..`, allowed in `deploy-exports/` and outside the repo
- refusals: a type outside the allow-list, a missing reference, and a manifest section the export doesn't carry

Kernel `ContentDeployTrashTest`: a page in the target's Trash is refused, not created again. It's its own class because with Trash on, the deletes in `ContentDeployTest` would only be soft deletes.
