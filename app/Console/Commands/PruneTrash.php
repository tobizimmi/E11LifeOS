<?php

namespace App\Console\Commands;

use App\Support\Trash;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('trash:prune')]
#[Description('Removes what has been in the trash for more than 30 days, for good')]
class PruneTrash extends Command
{
    public function handle(): int
    {
        $this->info(Trash::prune().' removed.');

        return self::SUCCESS;
    }
}
