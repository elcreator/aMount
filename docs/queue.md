# Queue and scheduler

Uploads need a worker. Two are supported, chosen with `queue.driver` in `core/custom/config/cms/settings/aMount.php`
(or `AMOUNT_QUEUE`):

- `auto` (default): [sTask](https://github.com/Seiger/sTask) when installed, otherwise the CMS task queue.
- `system`: the CMS task queue. Keep `php artisan system:task-worker` running (or let the scheduler start it).
- `stask`: sTask. Keep `php artisan stask:worker` running.

Scheduled rules and housekeeping are started by `amount:tick`, which aMount adds to the Laravel scheduler every minute.
That needs the usual one-line cron entry:

```
* * * * * cd /path/to/core && php artisan schedule:run >> /dev/null 2>&1
```

The Mounts tab shows which queue is active and whether it looks healthy. A run whose worker died is queued again
automatically after `limits.stale_after` seconds; every step is safe to repeat.

sTask (2.4 and newer) ends a task after `seiger.settings.sTask.execution_timeout` seconds, 900 unless you set it. A long run is
therefore several tasks, and a large file from or to a [computer](computers.md) goes on in the next one. A single file to another
store cannot be continued: when one needs longer than that, raise `execution_timeout` or use the `system` queue.

A run whose computer is asleep or offline ([My computer](computers.md)) has the status `waiting`: it has no task in the queue, and
`amount:tick` queues it again when it is time for the next try. A successful **Test**, count or transfer of the same mount, or **Try now**, queues it at once. It can be cancelled meanwhile.

## When something fails

A failed transfer, or one that finished without some of its files, leaves one entry from the source `aMount` in the CMS
event log, with the files and the reason for each. The task of a failed run is marked failed in the CMS task queue and in
sTask. Files kept because the name was taken, and cancelled runs, are not logged.
