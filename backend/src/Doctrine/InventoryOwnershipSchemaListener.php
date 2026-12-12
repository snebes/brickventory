<?php

declare(strict_types=1);

namespace App\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\ForeignKeyConstraint\ReferentialAction;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\TableEditor;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\ORM\Tools\ToolEvents;

#[AsDoctrineListener(event: ToolEvents::postGenerateSchema)]
final class InventoryOwnershipSchemaListener
{
    // Each association must also match its parent record's order, receipt or sales line.
    private const KEYS = [
        'inv_item_receipt_line' => [
            'inv_receipt_line_receipt_owner' => ['receipt_id', 'purchase_order_id', 'inv_item_receipt', 'purchase_order_id'],
            'inv_receipt_line_po_owner' => ['purchase_order_line_id', 'purchase_order_id', 'inv_purchase_order_line', 'purchase_order_id'],
        ],
        'inv_item_fulfillment_line' => [
            'inv_fulfill_line_header_owner' => ['fulfillment_id', 'sales_order_id', 'inv_item_fulfillment', 'sales_order_id'],
            'inv_fulfill_line_source_owner' => ['sales_order_line_id', 'sales_order_id', 'inv_sales_order_line', 'sales_order_id'],
        ],
        'inv_movement' => [
            'inv_movement_receipt_line_owner' => ['item_receipt_line_id', 'item_receipt_id', 'inv_item_receipt_line', 'receipt_id'],
            'inv_fulfill_movement_owner' => ['item_fulfillment_line_id', 'sales_order_line_id', 'inv_item_fulfillment_line', 'sales_order_line_id'],
        ],
    ];

    public function postGenerateSchema(GenerateSchemaEventArgs $event): void
    {
        $schema = $event->getSchema();
        $editor = $schema->edit();
        foreach (self::KEYS as $table => $keys) {
            if (!$schema->hasTable($table)) {
                continue;
            }

            $editor->modifyTableByUnquotedName($table, static function (TableEditor $editor) use ($schema, $keys): void {
                foreach ($keys as $name => [$id, $owner, $parent, $parentOwner]) {
                    if (!$schema->hasTable($parent)) {
                        continue;
                    }

                    $editor->addIndex(Index::editor()
                        ->setUnquotedName($name)
                        ->setUnquotedColumnNames($id, $owner)
                        ->create());
                    $editor->addForeignKeyConstraint(ForeignKeyConstraint::editor()
                        ->setUnquotedName($name)
                        ->setUnquotedReferencingColumnNames($id, $owner)
                        ->setUnquotedReferencedTableName($parent)
                        ->setUnquotedReferencedColumnNames('id', $parentOwner)
                        ->setOnDeleteAction(ReferentialAction::RESTRICT)
                        ->create());
                }
            });
        }

        $event->setSchema($editor->create());
    }
}
