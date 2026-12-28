<?php

namespace App\Support\Collections;

use App\Models\CollectionProperty;

/**
 * The kinds of columns with their names and symbols, most used first.
 */
class PropertyTypes
{
    public const ICONS = [
        CollectionProperty::TYPE_TEXT => '🔤',
        CollectionProperty::TYPE_NUMBER => '🔢',
        CollectionProperty::TYPE_DATE => '📅',
        CollectionProperty::TYPE_SELECT => '🏷',
        CollectionProperty::TYPE_CHECKBOX => '☑',
        CollectionProperty::TYPE_PERSON => '👤',
        CollectionProperty::TYPE_MULTI_SELECT => '☰',
        CollectionProperty::TYPE_LONG_TEXT => '📝',
        CollectionProperty::TYPE_URL => '🔗',
        CollectionProperty::TYPE_IMAGE => '🖼',
        CollectionProperty::TYPE_FILE => '📎',
        CollectionProperty::TYPE_RATING => '⭐',
        CollectionProperty::TYPE_PROGRESS => '📊',
        CollectionProperty::TYPE_RELATION => '🔀',
        CollectionProperty::TYPE_FORMULA => '🧮',
        CollectionProperty::TYPE_ROLLUP => '📈',
    ];

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            CollectionProperty::TYPE_TEXT => __('Text (single line)'),
            CollectionProperty::TYPE_NUMBER => __('Number, amount'),
            CollectionProperty::TYPE_DATE => __('Date'),
            CollectionProperty::TYPE_SELECT => __('Select'),
            CollectionProperty::TYPE_CHECKBOX => __('Checkbox'),
            CollectionProperty::TYPE_PERSON => __('Person'),
            CollectionProperty::TYPE_MULTI_SELECT => __('Multi-select'),
            CollectionProperty::TYPE_LONG_TEXT => __('Text (multi-line)'),
            CollectionProperty::TYPE_URL => __('Link'),
            CollectionProperty::TYPE_IMAGE => __('Images'),
            CollectionProperty::TYPE_FILE => __('Files / attachments'),
            CollectionProperty::TYPE_RATING => __('Rating (stars)'),
            CollectionProperty::TYPE_PROGRESS => __('Progress (%)'),
            CollectionProperty::TYPE_RELATION => __('Relation'),
            CollectionProperty::TYPE_FORMULA => __('Formula (calculated)'),
            CollectionProperty::TYPE_ROLLUP => __('Rollup (from relations)'),
        ];
    }
}
