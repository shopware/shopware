---
title: Reindex instead of aborting when an analyzer is missing from the live index
issue: #18117
---
# Core
* Changed `Shopware\Elasticsearch\Framework\Indexing\IndexMappingUpdater::update` to schedule a reindex of the entity when `putMapping` fails with `has not been configured in mappings`, so `system:update:finish` no longer aborts when a mapping references an analyzer the live index does not define.
