---
title: Reindex instead of aborting when an analyzer is missing from the live index
issue: #18117
---
# Core
* Changed `Shopware\Elasticsearch\Framework\Indexing\IndexMappingUpdater::update` to schedule a reindex of the entity when `putMapping` fails with `has not been configured in mappings`, so `system:update:finish` no longer aborts when a mapping references an analyzer the live index does not define.
* Changed `Shopware\Elasticsearch\Framework\Indexing\IndexMappingUpdater::update` to also schedule a reindex when `putMapping` fails with `conflicts with existing mapper` or `cannot change object mapping from`, as on 6.7.
* Changed `Shopware\Elasticsearch\Framework\Indexing\IndexMappingUpdater::update` to store the entities to reindex as soon as a mapping error is found, and to update the mapping of all remaining entities before it rethrows the first error.
* Changed `Shopware\Elasticsearch\Framework\SystemUpdateListener` to log a failed mapping update or a reindex that cannot be scheduled on the `elasticsearch` channel, instead of failing `system:update:finish`.
___
# Upgrade Information
## Elasticsearch errors no longer fail `system:update:finish`
`system:update:finish` no longer fails when the Elasticsearch mapping update or the scheduling of a reindex fails.
The error is logged on the `elasticsearch` channel, and the update continues.
`SHOPWARE_ES_THROW_EXCEPTION` no longer affects the system update.
`bin/console es:mapping:update` still fails on a mapping error when `SHOPWARE_ES_THROW_EXCEPTION` is enabled.
When the mapping update hits a mapping error that needs a reindex, the entity is scheduled for a reindex, and the system update dispatches it.
If the reindex cannot be scheduled, it is retried on the next system update.
