> **Beta:** this repo is considered beta and should not be used in production.

# silverstripe-dataobject-json

Configure DataObjects from JSON or YAML files committed with the code. The sibling of
[silverstripe-elemental-json](https://github.com/brad-tipper/silverstripe-elemental-json): that one owns a page's
blocks, this one owns **sets of records**, usually the child pages under a holder page (work items, articles,
products), and the **taxonomies** they are tagged with.

- A **collection** maps a folder of files to a class and, optionally, a holder page.
- Records are **created and updated on `dev/build`** (every deploy runs it), or with `sake tasks:dataobject-json-sync`.
- Existing records are **adopted** on the first sync, not duplicated.
- Assets are only committed files (beside the record file, or in the shared assets folder), imported into a read-only media folder.

## Install

```sh
composer config repositories.dataobject-json vcs https://github.com/brad-tipper/silverstripe-dataobject-json
composer require bradtipper/silverstripe-dataobject-json:^0.2
```

## Layout

```text
app/content/
  work/                    the "work" collection; a file's name is the record's key (and URL segment for pages)
    venture-build.yml
    venture-build/
      cover.jpg            referenced from venture-build.yml as @cover.jpg
  taxonomies/
    category.yml
  assets/                  any structure you like, for shared files
    icons/arrow.svg        referenced from any file as @icons/arrow.svg
```

`@path` is looked up in the folder named after the record file first, then in `assets/`; matching both is an error.
Files are imported under `asset_folder` (default `Managed`) and are read-only in the CMS while the committed file
exists. Once it is removed from the repository, the imported copy can be deleted in the CMS.

## Collections

```yaml
BradTipper\DataObjectJson\DataObjectJson:
  collections:
    work:
      class: App\Pages\WorkItem    # required
      holder: work                 # slug of the holder page
      dir: work                    # folder under app/content/ (default: the collection name)
      taxonomies:                  # relation => root term its values are under
        Categories: Category
      on_missing: delete           # file removed: 'release' (default, keep and unlock) or 'delete'
```

The holder page must exist before the sync runs: create it in the CMS, or with `silverstripe-elemental-json`
(which this module runs after).

- **Page classes** become children of the holder (`ParentID`). The URL segment is the file name, or `url_segment:`.
- **Other DataObjects** need `holder_relation:` (the `has_one` that points at the holder) if a holder is set, and may
  set `match: Title` so existing records are adopted by that field.

A missing collection folder is skipped, so it is never read as "delete everything".

## A record file

```yaml
# app/content/work/venture-build.yml
title: Venture Build               # db fields: snake_case, camelCase or the field name
work_date: 2022-05-04
cover: '@cover.jpg'          # has_one to a file
categories: [Branding, Web]        # many_many: names
client_record: acme                # has_one: a name (see below)
content: |-
  <p>HTML, with <img src="@detail.jpg" alt="Detail"> and <a href="page:about">page links</a>.</p>
images:                            # has_many: owned child records, matched by position
  - {caption: One, image: '@one.jpg'}
```

Anything that is not a field or relation is an error naming the file and path.

**References** (`has_one` / `many_many` to something other than a file) are matched by: taxonomy term name; the file
key, if a collection manages that class; otherwise a unique `Name`, `Title` or `URLSegment`. References are applied
after all records are written, so records may refer to each other.

## Taxonomies

With `silverstripe/taxonomy`:

```yaml
# app/content/taxonomies/category.yml
name: Category
terms:
  - Branding
  - {name: Print, children: [Posters, Packaging]}
```

Terms are matched by name under their parent. A term the sync created is deleted when it leaves the file; terms added
in the CMS are left alone. Refer to a term by name under the relation's configured root, by path (`Category/Print`),
or by a name that is unique.

## Lock records in the CMS

```yaml
App\Pages\WorkItem:
  extensions:
    - BradTipper\DataObjectJson\Extensions\ManagedRecordExtension
```

Fields the file sets become read-only and the record cannot be deleted or archived. Add the class's own fields in
`beforeUpdateCMSFields()` so the extension sees them.

## Running it

```sh
sake db:build                                   # syncs after the build (errors throw in dev, are logged in live)
sake tasks:dataobject-json-sync --dry-run
sake tasks:dataobject-json-sync --collection=work --force
```
