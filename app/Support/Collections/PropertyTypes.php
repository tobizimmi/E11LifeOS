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
        CollectionProperty::TYPE_EMAIL => '✉',
        CollectionProperty::TYPE_PHONE => '📞',
        CollectionProperty::TYPE_URL => '🔗',
        CollectionProperty::TYPE_ADDRESS => '📍',
        CollectionProperty::TYPE_IMAGE => '🖼',
        CollectionProperty::TYPE_FILE => '📎',
        CollectionProperty::TYPE_RATING => '⭐',
        CollectionProperty::TYPE_PROGRESS => '📊',
        CollectionProperty::TYPE_RELATION => '🔀',
        CollectionProperty::TYPE_FORMULA => '🧮',
        CollectionProperty::TYPE_ROLLUP => '📈',
        CollectionProperty::TYPE_LOOKUP => '🔎',
        CollectionProperty::TYPE_BUTTON => '👆',
        CollectionProperty::TYPE_DOCUMENTS => '📄',
        CollectionProperty::TYPE_AUTO_NUMBER => '🔢',
        CollectionProperty::TYPE_CREATED_AT => '🕒',
        CollectionProperty::TYPE_CREATED_BY => '👥',
        CollectionProperty::TYPE_UPDATED_AT => '🔁',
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
            CollectionProperty::TYPE_EMAIL => __('E-mail'),
            CollectionProperty::TYPE_PHONE => __('Phone'),
            CollectionProperty::TYPE_URL => __('Link'),
            CollectionProperty::TYPE_ADDRESS => __('Place with address'),
            CollectionProperty::TYPE_IMAGE => __('Images'),
            CollectionProperty::TYPE_FILE => __('Files / attachments'),
            CollectionProperty::TYPE_RATING => __('Rating (stars)'),
            CollectionProperty::TYPE_PROGRESS => __('Progress (%)'),
            CollectionProperty::TYPE_RELATION => __('Relation'),
            CollectionProperty::TYPE_FORMULA => __('Formula (calculated)'),
            CollectionProperty::TYPE_ROLLUP => __('Rollup (from relations)'),
            CollectionProperty::TYPE_LOOKUP => __('Value from a relation'),
            CollectionProperty::TYPE_BUTTON => __('Button'),
            CollectionProperty::TYPE_DOCUMENTS => __('Documents & mails'),
            CollectionProperty::TYPE_AUTO_NUMBER => __('Running number'),
            CollectionProperty::TYPE_CREATED_AT => __('Created on'),
            CollectionProperty::TYPE_CREATED_BY => __('Created by'),
            CollectionProperty::TYPE_UPDATED_AT => __('Last changed'),
        ];
    }
}
