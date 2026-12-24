<?php

namespace Elcreator\aMount\Mcp\Tools;

use Elcreator\aMount\Mcp\AmountTool;
use Elcreator\aMount\Mcp\Operations;
use Elcreator\aMount\Services\Delivery;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('amount.recall')]
#[Description('Bring files that aMount offloaded earlier back to the site (ids from amount.files, at most 200, all from the same rule). Background run: returns a run uuid for amount.status. Without `to` each file goes back to its original place; with `to` into that site folder. When a name is taken there and on_conflict is not given, the call is refused before anything is written, with the names and the values to choose from (replacing is destructive, like delete_remote); executable and server-configuration files are written only when eMCP allows code for this call (code tools, mcp:code scope) and the manager may edit code; and the destination must be modifiable by the manager in the file manager.')]
class RecallTool extends AmountTool implements WritesSite
{
    protected function run(Delivery $delivery, array $args): array
    {
        return Operations::recall($delivery, $args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'files' => $schema->array()->items($schema->integer())->required()->description('File ids from amount.files, e.g. [12, 13]'),
            'to' => $schema->string()->description('Site folder to restore into, e.g. "assets/restored" (default: original location)'),
            'on_conflict' => $schema->string()->description('What to do when a name is already taken there: "rename" stores the new file under a free name such as "photo(1).jpg"; "skip" keeps the file already here; "newer" replaces it only with a newer one; "overwrite" replaces it. "newer" and "overwrite" need destructive permission. Leave it out unless the person said what they want: if a name is taken, nothing is written and the error lists the names.'),
            'overwrite' => $schema->boolean()->description('The same as on_conflict="overwrite". Default false.'),
            'delete_remote' => $schema->boolean()->description('Delete the remote copy after a verified download (destructive). Default false.'),
        ];
    }
}
