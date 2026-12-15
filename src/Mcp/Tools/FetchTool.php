<?php

namespace Elcreator\aMount\Mcp\Tools;

use Elcreator\aMount\Mcp\AmountTool;
use Elcreator\aMount\Mcp\Operations;
use Elcreator\aMount\Services\Delivery;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('amount.fetch')]
#[Description('Download a file, or the files in a folder (recursive=true recreates the whole tree, empty folders included, up to 2000 files and folders; else the files directly inside, up to 200), from a storage mount into a site folder, in the background; returns a run uuid for amount.status. The mount may be one of the person\'s own computers (amount.computers): "from my computer mypc, folder 2025/08 of sqlbackups, into backups" is mount="mypc", remote="sqlbackups/2025/08", to="backups", recursive=true. Nothing follows the remote folder by itself: to bring files added there later, repeat the same call, and only what is new is written. Google documents arrive as Office files (.docx, .xlsx, .pptx). When a name is taken here, a newer file replaces an older one only if destructive tools are allowed for this call; otherwise it is kept, and every file not written is listed with its reason in amount.status (`not_written`); failures also go to the CMS event log. Executable and server-configuration files are written only when eMCP allows code for this call (code tools, mcp:code scope) and the manager may edit code; the destination must be a folder the manager can modify (a missing one is created where they may create it), and a recursive fetch leaves out the files whose subfolder here the manager may not add to (listed in `skipped`, counted in `skipped_total`); files from a computer fill a site folder only up to its quota.')]
class FetchTool extends AmountTool implements WritesSite
{
    protected function run(Delivery $delivery, array $args): array
    {
        return Operations::fetch($delivery, $args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'mount' => $schema->string()->required()->description('Mount uuid (preferred) or name'),
            'remote' => $schema->string()->required()->description('Remote file or folder, e.g. "Backups/db-2026-10-16.sql.gz"'),
            'to' => $schema->string()->required()->description('Site folder to download into, e.g. "assets/backup"'),
            'recursive' => $schema->boolean()->description('Include subfolders, empty ones too, recreating them under `to`. Default false.'),
            'on_conflict' => $schema->string()->description('"skip" keeps a file already here; "newer" lets a newer file replace an older one (needs destructive permission). Default: newer when destructive tools are allowed, else skip.'),
            'site' => $schema->string()->description('The site the person named ("site.com"): refused if this installation does not serve it.'),
            'delete_remote' => $schema->boolean()->description('Delete the remote copy after a verified download (destructive). Default false.'),
        ];
    }
}
