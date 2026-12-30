# Exponential Platform Layouts & Ibexa CMS integration

## Installation instructions

### Use Composer

Run the following command to install Exponential Platform Layouts & Ibexa CMS integration:

```bash
composer require netgen/layouts-ibexa
```

Symfony Flex will automatically enable the bundle and import the routes.

### Install frontend assets

Run the following command to install frontend assets:

```bash
php bin/console assets:install --symlink --relative
```

## Layouts in MongoDB

If the content of the site is in MongoDB, Exponential Platform Layouts keeps its layouts there too. Nothing has to be
configured: the address of the database decides. The content kernel and `se7enxweb/layouts-core` have to be versions
which can work with MongoDB, and the server has to be a replica set.

### What is different from an SQL database

**On MongoDB there are only the layouts of Exponential Layouts.** The layouts, blocks, lists and mappings are in the
collections `explayouts_*`, which Exponential Layouts uses as well. There are no collections for the tables
`nglayouts_*`, so leave the option `netgen_layouts.storage` at `auto`, or set it to `exponential`.

So a site on MongoDB can do with layouts what Exponential Layouts can do, and no more. What it cannot hold is refused
with a message, and nothing is stored. Among other things:

- Mappings have no groups and no description.
- A block has one list at most. The items and the query of a list are the same in all languages, and lists have no slots.
- Only content can be picked as an item of a list.
- Blocks, view types, layout types, queries, targets and conditions which Exponential Layouts does not know cannot be used.
- A zone which shows the blocks of a shared layout cannot have blocks of its own.

A site which needs one of these has to keep its database in SQL. Layouts in the tables `nglayouts_*` of an SQL database
are not moved to MongoDB.

### Two changes at the same time

If two editors change the same layout at the same moment, the second one waits for the first one where MongoDB allows it.
Otherwise it gets a message that nothing was saved, and can try again.

## Copyright

Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.

The copyright notices of the original authors stay valid.
