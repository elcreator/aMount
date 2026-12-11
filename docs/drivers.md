# Installing drivers from the manager

Administrators can also click **Install** next to a missing driver in the manager. The page doesn't run Composer
itself: it queues a task for the CMS task worker (the same queue the Extras module installs through) and shows its
progress. That needs a running `system:task-worker` (the CMS cron line starts it) and a `core/vendor` directory the
worker can write to. Other managers see the command to pass on.

## See it in action

[![Driver list grouped by kind](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/03-driver-list.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/03-driver-list.mp4)

[![Installing a driver from the page](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/18-driver-install.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/18-driver-install.mp4)

> **Upgrading from a version that required S3, SFTP and WebDAV:** `composer update` removes those packages if nothing
> else needs them, and mounts using them then report the install command instead of connecting. Install the drivers
> you use as in [Install](../README.md#install) before or after updating.
