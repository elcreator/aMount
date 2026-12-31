<?php

namespace Elcreator\aMount\Mcp\Tools;

use Elcreator\aMount\Mcp\AmountTool;
use Elcreator\aMount\Mcp\Operations;
use Elcreator\aMount\Services\Delivery;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('amount.status')]
#[IsReadOnly]
#[Description('Read-only. Progress of ONE run started by amount.deliver, amount.fetch, amount.recall or amount.measure: status (queued/scanning/uploading/waiting/done/failed/cancelled; `waiting` = the computer is asleep or offline, the run goes on by itself from where it stopped, next try at `waits_until`; poll it rarely), finished, percent, files and bytes done/total, current_file, message, for a finished measurement `usage`, and for a download `not_written`: the files and folders not written, each with `reason` and `kept` (true = it was here already and was left alone, not an error; first 50, all counted in `not_written_total`), and `renamed`: files stored under a free name because theirs was taken, each with `path` and `stored_as`. This is the way to poll long operations; repeat every few seconds until `finished` is true. Only runs the manager started or owns are visible.')]
class StatusTool extends AmountTool
{
    protected function run(Delivery $delivery, array $args): array
    {
        return Operations::status($delivery, $args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'run' => $schema->string()->required()->description('Run uuid returned by a starting tool'),
        ];
    }
}
