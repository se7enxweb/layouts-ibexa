<?php

declare(strict_types=1);

namespace Netgen\Layouts\Ibexa\Persistence\MongoDb;

use Ibexa\DoctrineSchema\MongoDb\CollectionProvider;

/**
 * The collections of Exponential Layouts, with the fields, defaults and indexes of its SQL tables, and the list of
 * actions with which Exponential is told about changes.
 *
 * @internal
 */
final class Collections implements CollectionProvider
{
    public function getCollections(): array
    {
        return [
            'explayouts_layout' => [
                'counter' => 'id',
                'fields' => [
                    'created' => ['integer', 0],
                    'description' => ['text', null],
                    'id' => ['integer', null],
                    'identifier' => ['text', ''],
                    'layout_type' => ['text', ''],
                    'main_language_code' => ['text', ''],
                    'modified' => ['integer', 0],
                    'name' => ['text', ''],
                    'shared' => ['integer', 0],
                    'status' => ['integer', 1],
                ],
                'indexes' => [
                    'PRIMARY' => [['id'], true],
                    'idx_layout_identifier_status' => [['identifier', 'status'], true],
                    'idx_layout_status' => [['status'], false],
                ],
            ],
            'explayouts_zone' => [
                'counter' => 'id',
                'fields' => [
                    'id' => ['integer', null],
                    'identifier' => ['text', ''],
                    'layout_id' => ['integer', 0],
                    'linked_layout_id' => ['integer', null],
                    'linked_zone_identifier' => ['text', null],
                    'position' => ['integer', 0],
                    'status' => ['integer', 1],
                ],
                'indexes' => [
                    'PRIMARY' => [['id'], true],
                    'idx_zone_layout_status' => [['layout_id', 'status'], false],
                    'idx_zone_position' => [['position'], false],
                ],
            ],
            'explayouts_block' => [
                'counter' => 'id',
                'fields' => [
                    'always_available' => ['integer', 1],
                    'config' => ['text', null],
                    'definition_identifier' => ['text', ''],
                    'id' => ['integer', null],
                    'item_view_type' => ['text', ''],
                    'layout_id' => ['integer', 0],
                    'name' => ['text', ''],
                    'parent_id' => ['integer', 0],
                    'placeholder' => ['text', ''],
                    'position' => ['integer', 0],
                    'status' => ['integer', 1],
                    'translatable' => ['integer', 1],
                    'uuid' => ['text', ''],
                    'view_type' => ['text', ''],
                    'zone_id' => ['integer', 0],
                ],
                'indexes' => [
                    'PRIMARY' => [['id'], true],
                    'idx_block_layout_status' => [['layout_id', 'status'], false],
                    'idx_block_position' => [['position'], false],
                    'idx_block_uuid' => [['uuid'], false],
                    'idx_block_zone_status' => [['zone_id', 'status'], false],
                ],
            ],
            'explayouts_block_parameter' => [
                'counter' => 'id',
                'fields' => [
                    'block_id' => ['integer', 0],
                    'id' => ['integer', null],
                    'name' => ['text', ''],
                    'value' => ['text', null],
                ],
                'indexes' => [
                    'PRIMARY' => [['id'], true],
                    'idx_block_parameter_block' => [['block_id'], false],
                    'idx_block_parameter_block_name' => [['block_id', 'name'], true],
                ],
            ],
            'explayouts_block_parameter_translation' => [
                'counter' => 'id',
                'fields' => [
                    'block_id' => ['integer', 0],
                    'id' => ['integer', null],
                    'language_code' => ['text', ''],
                    'modified' => ['integer', 0],
                    'name' => ['text', ''],
                    'outdated' => ['integer', 0],
                    'source_hash' => ['text', ''],
                    'value' => ['text', null],
                ],
                'indexes' => [
                    'PRIMARY' => [['id'], true],
                    'idx_block_parameter_translation_block' => [['block_id'], false],
                    'idx_block_parameter_translation_block_name_language' => [['block_id', 'name', 'language_code'], true],
                ],
            ],
            'explayouts_collection' => [
                'counter' => 'id',
                'fields' => [
                    'block_id' => ['integer', 0],
                    'collection_type' => ['text', 'manual'],
                    'id' => ['integer', null],
                    'limit_value' => ['integer', 0],
                    'offset_value' => ['integer', 0],
                    'status' => ['integer', 1],
                ],
                'indexes' => [
                    'PRIMARY' => [['id'], true],
                    'idx_collection_block' => [['block_id'], true],
                ],
            ],
            'explayouts_collection_item' => [
                'counter' => 'id',
                'fields' => [
                    'collection_id' => ['integer', 0],
                    'config' => ['text', null],
                    'id' => ['integer', null],
                    'item_type' => ['text', 'manual'],
                    'position' => ['integer', 0],
                    'value_id' => ['integer', 0],
                    'value_type' => ['text', 'ez_content'],
                    'view_type' => ['text', ''],
                ],
                'indexes' => [
                    'PRIMARY' => [['id'], true],
                    'idx_collection_item_collection_position' => [['collection_id', 'position'], false],
                ],
            ],
            'explayouts_collection_query' => [
                'counter' => 'id',
                'fields' => [
                    'collection_id' => ['integer', 0],
                    'id' => ['integer', null],
                    'parameters' => ['text', null],
                    'query_type' => ['text', ''],
                ],
                'indexes' => [
                    'PRIMARY' => [['id'], true],
                    'idx_collection_query_collection' => [['collection_id'], true],
                ],
            ],
            'explayouts_rule' => [
                'counter' => 'id',
                'fields' => [
                    'activate_with_layout' => ['text', ''],
                    'enabled' => ['integer', 1],
                    'id' => ['integer', null],
                    'layout_id' => ['integer', 0],
                    'priority' => ['integer', 0],
                ],
                'indexes' => [
                    'PRIMARY' => [['id'], true],
                    'idx_rule_enabled_priority' => [['enabled', 'priority'], false],
                ],
            ],
            'explayouts_rule_condition' => [
                'counter' => 'id',
                'fields' => [
                    'condition_type' => ['text', ''],
                    'condition_value' => ['text', ''],
                    'id' => ['integer', null],
                    'rule_id' => ['integer', 0],
                ],
                'indexes' => [
                    'PRIMARY' => [['id'], true],
                    'idx_rule_condition_rule' => [['rule_id'], false],
                ],
            ],
            'explayouts_rule_target' => [
                'counter' => 'id',
                'fields' => [
                    'id' => ['integer', null],
                    'rule_id' => ['integer', 0],
                    'target_type' => ['text', ''],
                    'target_value' => ['text', ''],
                ],
                'indexes' => [
                    'PRIMARY' => [['id'], true],
                    'idx_rule_target_rule' => [['rule_id'], false],
                ],
            ],
            'explayouts_share' => [
                'counter' => 'id',
                'fields' => [
                    'created' => ['integer', 0],
                    'id' => ['integer', null],
                    'layout_id' => ['integer', 0],
                    'token' => ['text', ''],
                ],
                'indexes' => [
                    'PRIMARY' => [['id'], true],
                    'idx_share_layout' => [['layout_id'], false],
                    'idx_share_token' => [['token'], true],
                ],
            ],
            'explayouts_layout_version' => [
                'counter' => 'id',
                'fields' => [
                    'archived' => ['integer', 0],
                    'data' => ['text', null],
                    'id' => ['integer', null],
                    'layout_created' => ['integer', 0],
                    'layout_id' => ['integer', 0],
                    'layout_identifier' => ['text', ''],
                    'name' => ['text', ''],
                    'published' => ['integer', 0],
                    'version' => ['integer', 0],
                ],
                'indexes' => [
                    'PRIMARY' => [['id'], true],
                    'idx_layout_version_identifier_version' => [['layout_identifier', 'version'], true],
                ],
            ],
            'ezpending_actions' => [
                'counter' => 'id',
                'fields' => [
                    'action' => ['text', ''],
                    'created' => ['integer', null],
                    'id' => ['integer', null],
                    'param' => ['text', null],
                ],
                'indexes' => [
                    'PRIMARY' => [['id'], true],
                    'ezpending_actions_action' => [['action'], false],
                    'ezpending_actions_created' => [['created'], false],
                ],
            ],
        ];
    }
}
