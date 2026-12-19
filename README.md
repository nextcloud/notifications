<!--
  - SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-FileCopyrightText: 2015-2016 ownCloud, Inc.
  - SPDX-License-Identifier: AGPL-3.0-only
-->
# Notifications

[![REUSE status](https://api.reuse.software/badge/github.com/nextcloud/notifications)](https://api.reuse.software/info/github.com/nextcloud/notifications)

The Notifications app implements [Nextcloud](https://github.com/nextcloud/server/)’s
notification backend and web interface. Other apps use the notification API to send
notifications to users, while clients can use it to read and dismiss them. Depending
on configuration, notifications can also be delivered by email or push notification.
Administrators can also generate notifications directly via the command line or HTTP
API.

Examples include:

* 📑 [Comments](https://github.com/nextcloud/server/tree/master/apps/comments): Another user mentioned you in a comment on a file
* 📬 [Federated file sharing](https://github.com/nextcloud/server/tree/master/apps/federatedfilesharing): You received a new remote share
* 🚢 [Update notification](https://github.com/nextcloud/server/tree/master/apps/updatenotification): Available update for an app or Nextcloud itself
* 📣 [Announcement center](https://github.com/nextcloud/announcementcenter): An announcement was posted by an admin

## Screenshot

![Screenshot of the notification icon and dropdown](docs/screenshot.png)

## Push mechanisms

- **[Web push](docs/webpush-v2.md)** delivers notifications through a browser
  push service, including when no Nextcloud tab is open.
- **[Mobile push](docs/push-v2.md)** delivers notifications to the official
  Google Play and Apple App Store apps through a push proxy and Google or
  Apple push services.
- **Client Push** ([`notify_push`](https://github.com/nextcloud/notify_push))
  signals connected clients about server-side changes, reducing polling.
  When available, the Notifications web interface can use it to fetch updated
  notifications.

Client Push and web push can be used together. When both are available, the
web interface uses Client Push to refresh notifications while a tab is open;
web push can still deliver background notifications when no tab is open.

## Activity and notifications

The [Activity app](https://github.com/nextcloud/activity) records events in an
activity stream. The Notifications app delivers notifications that users can
view and dismiss. Nextcloud provides separate Activity and Notification APIs.

The Activity app can use the Notification API to generate notifications for
activity events, depending on the event and user settings. Other apps can also
create notifications directly through the Notification API.

## Documentation

- [Send and resolve notifications from an app](docs/notification-workflow.md)
- [Read and dismiss notifications from a client: v2](docs/ocs-endpoint-v2.md) ([v1](docs/ocs-endpoint-v1.md))
- [Integrate mobile push notifications](docs/push-v2.md)
- [Integrate web push notifications](docs/webpush-v2.md)
- [Generate notifications as an administrator](docs/admin-notifications.md)

## Contributing to the Notifications app

### Install and enable the Notifications app

- Clone this app into the `apps` folder of your Nextcloud instance.
  Choose a branch compatible with your Nextcloud version; supported versions
  are listed in that branch's `appinfo/info.xml`. Replace `BRANCH` below
  with the chosen branch name.

```bash
git clone --branch BRANCH https://github.com/nextcloud/notifications.git
cd notifications
```

- From the app's root folder, install dependencies and build the frontend.
  This requires Composer, Node.js and npm; see `package.json` for supported
  Node.js and npm versions.

```bash
make dev-setup
make build-js-production
```

- Log in to Nextcloud as an administrator, go to **Apps**, and enable
  **Notifications**.

- After changing frontend code, run `make build-js-production` again.
 
