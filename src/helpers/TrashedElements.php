<?php

namespace anvildev\booked\helpers;

use craft\db\Query;

/**
 * A soft delete keeps an element's rows for a restore (#197). A form does not
 * show a trashed element, so a sync that replaces all links with the posted
 * ones would drop the links to it. These helpers keep them.
 */
final class TrashedElements
{
    /**
     * @param array<int|string> $ids
     * @return int[] The ids among $ids whose element is in the trash
     */
    public static function ids(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (empty($ids)) {
            return [];
        }

        return array_map('intval', (new Query())
            ->select(['id'])
            ->from('{{%elements}}')
            ->where(['id' => $ids])
            ->andWhere(['not', ['dateDeleted' => null]])
            ->column());
    }

    /**
     * The condition for a sync's delete: the owner's links, except the ones to
     * trashed elements.
     *
     * @param class-string<\yii\db\ActiveRecord> $recordClass
     * @return array{0: array<mixed>, 1: int[]} The delete condition, and the kept (trashed) target ids
     */
    public static function syncCondition(string $recordClass, string $ownerColumn, int $ownerId, string $targetColumn): array
    {
        $kept = self::ids($recordClass::find()->select([$targetColumn])->where([$ownerColumn => $ownerId])->column());
        $condition = [$ownerColumn => $ownerId];

        return [$kept ? ['and', $condition, ['not', [$targetColumn => $kept]]] : $condition, $kept];
    }
}
