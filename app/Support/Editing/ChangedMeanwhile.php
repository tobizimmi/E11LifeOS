<?php

namespace App\Support\Editing;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Someone else changed the very same field while the form was open. Nothing is saved; the message
 * says what stands there now, and saving again takes the own version.
 */
class ChangedMeanwhile extends ConflictHttpException
{
    /**
     * @param  array<string, ?string>  $fields  name => what stands there now (null: cannot be shown in a line)
     */
    public function __construct(public readonly array $fields)
    {
        $list = implode(', ', array_map(fn (string $name, ?string $value): string => $value === null ? self::label($name) : self::label($name).' („'.$value.'“)', array_keys($fields), $fields));

        parent::__construct(__('Someone else has changed this in the meantime: :fields. Nothing is lost – save again to take your version.', ['fields' => $list]));
    }

    private static function label(string $name): string
    {
        $label = ucfirst(str_replace('_', ' ', (string) preg_replace('/_(on|at|id)$/', '', $name)));

        return __($label);
    }
}
