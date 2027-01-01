<!--
  - SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcHeaderMenu
		v-if="!shutdown"
		id="notifications"
		v-model:open="open"
		class="notifications-button"
		:excludeClickOutsideSelectors="['.popover']"
		:aria-label="t('notifications', 'Notifications')"
		:title="t('notifications', 'Notifications')"
		@opened="onOpen">
		<template #trigger>
			<IconNotification
				:size="20"
				:showDot="notifications.length !== 0 || webNotificationsGranted === null"
				:showWarning="hasThrottledPushNotifications" />
		</template>

		<!-- Notifications list content -->
		<div v-if="open || hasOpened" class="notification-container">
			<transition name="fade" mode="out-in">
				<transition-group
					v-if="notifications.length > 0"
					class="notification-wrapper"
					name="list"
					tag="ul"
					:css="open"
					@beforeLeave="onBeforeLeave">
					<NotificationItem
						v-if="hasThrottledPushNotifications"
						:key="-2016"
						:notification="fairUsePolicyNotification" />
					<NotificationItem
						v-for="(notification, index) in notifications"
						:key="notification.notificationId"
						:ref="(el) => setItemRef(el, notification.notificationId)"
						:class="{ 'notification--new': notification.notificationId > lastOpenMaxId }"
						:notification="notification"
						@remove="onRemove(index)"
						@dismiss="onDismiss(notification, index)"
						@close="open = false" />
				</transition-group>

				<!-- No notifications -->
				<NcEmptyContent
					v-else
					:name="emptyContentMessage"
					:description="emptyContentDescription">
					<template #icon>
						<div v-if="showInboxZero && !hasThrottledPushNotifications" class="inbox-zero-celebrate">
							<span
								v-for="i in 8"
								:key="i"
								class="confetti-dot"
								:style="`--confetti-i: ${i - 1}`" />
							<svg class="inbox-zero-check" viewBox="0 0 52 52" xmlns="http://www.w3.org/2000/svg">
								<circle
									class="inbox-zero-circle"
									cx="26"
									cy="26"
									r="22" />
								<polyline class="inbox-zero-checkmark" points="14,26 22,34 38,18" />
							</svg>
						</div>
						<IconBellOutline v-else-if="!hasThrottledPushNotifications" />
						<span v-else class="icon icon-alert-outline" />
					</template>

					<template v-if="hasThrottledPushNotifications" #action>
						<NcButton
							variant="primary"
							href="https://nextcloud.com/fairusepolicy"
							target="_blank"
							rel="noreferrer noopener">
							<template #icon>
								<IconMessageOutline :size="20" />
							</template>
							{{ t('notifications', 'Contact Nextcloud GmbH') }} ↗
						</NcButton>
					</template>
				</NcEmptyContent>
			</transition>

			<div class="notification-footer">
				<NcButton
					variant="tertiary"
					:href="settingsUrl"
					:aria-label="notifications.length > 0 ? t('notifications', 'Notification settings') : undefined"
					:title="notifications.length > 0 ? t('notifications', 'Notification settings') : undefined">
					<template #icon>
						<IconCogOutline :size="20" />
					</template>
					<template v-if="notifications.length === 0">
						{{ t('notifications', 'Notification settings') }}
					</template>
				</NcButton>
				<NcButton
					v-if="notifications.length > 0"
					variant="tertiary"
					wide
					@click="onDismissAll">
					<template #icon>
						<IconClose :size="20" />
					</template>
					{{ t('notifications', 'Dismiss all notifications') }}
				</NcButton>
			</div>
		</div>
	</NcHeaderMenu>
</template>

<script>
import { getCurrentUser, getRequestToken } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import { getCapabilities } from '@nextcloud/capabilities'
import { showError } from '@nextcloud/dialogs/toast'
import { emit, subscribe, unsubscribe } from '@nextcloud/event-bus'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { listen } from '@nextcloud/notify_push'
import { generateOcsUrl, generateUrl, imagePath } from '@nextcloud/router'
import { defineAsyncComponent } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcHeaderMenu from '@nextcloud/vue/components/NcHeaderMenu'
import IconBellOutline from 'vue-material-design-icons/BellOutline.vue'
import IconClose from 'vue-material-design-icons/Close.vue'
import IconCogOutline from 'vue-material-design-icons/CogOutline.vue'
import IconMessageOutline from 'vue-material-design-icons/MessageOutline.vue'
import IconNotification from './Components/IconNotification.vue'
import {
	getNotificationsData,
	setCurrentTabAsActive,
} from './services/notificationsService.js'
import { createWebNotification } from './services/webNotificationsService.js'
import {
	setWebPush,
} from './services/webPushService.js'

const sessionKeepAlive = loadState('core', 'config', { session_keepalive: true }).session_keepalive
const hasThrottledPushNotifications = loadState('notifications', 'throttled_push_notifications')
const webPushForBrowsersEnabled = getCapabilities()?.notifications?.push?.includes('webpush-browsers')

const fairUsePolicyNotification = {
	// Required properties
	notificationId: -1,
	app: 'core',
	user: '',
	datetime: 'warning',
	objectId: '',
	objectType: '',
	subject: t('notifications', 'Push notifications might be unreliable'),
	message: t('notifications', 'Nextcloud GmbH sponsors a free push notification gateway for private users. To ensure good service, the gateway limits the number of push notifications per server. For enterprise users, a more scalable gateway is available. Contact Nextcloud GmbH for more information.'),
	link: 'https://nextcloud.com/fairusepolicy',
	actions: [],
	// Optional properties
	externalLink: 'https://nextcloud.com/fairusepolicy',
	icon: imagePath('core', 'actions/alert-outline.svg'),
}

export default {
	name: 'NotificationsApp',

	components: {
		IconBellOutline,
		IconClose,
		IconCogOutline,
		IconMessageOutline,
		IconNotification,
		NcButton,
		NcEmptyContent,
		NcHeaderMenu,
		NotificationItem: defineAsyncComponent(() => import('./Components/NotificationItem.vue')),
	},

	setup() {
		// Non-reactive, instance-scoped registry of NotificationItem refs.
		// Used to move focus to a neighbor before an item is removed (focus-trap workaround).
		const itemRefs = new Map()
		const setItemRef = (el, notificationId) => {
			if (el) {
				itemRefs.set(notificationId, el)
			} else {
				itemRefs.delete(notificationId)
			}
		}

		return {
			fairUsePolicyNotification,
			hasThrottledPushNotifications,
			itemRefs,
			settingsUrl: generateUrl('/settings/user/notifications'),
			setItemRef,
		}
	},

	data() {
		return {
			webNotificationsGranted: false,
			backgroundFetching: false,
			hasNotifyPush: false,
			shutdown: false,
			notifications: [],
			lastETag: null,
			lastTabId: null,
			userStatus: null,
			tabId: null,

			/**
			 * Notifications older than this ID will not do a web notification.
			 *
			 * Sometimes a notification got "newly mounted" while being old.
			 * This can happen when a user has many notifications (100-1).
			 * The UI first only loads (100-76), if any notification is then
			 * resolved (e.g. by deleting or reading a chat), further old
			 * notifications (75+74) would be added to the UI and triggered
			 * a web notification (including call sound) in the past.
			 *
			 * This threshold ID is therefore updated to only higher values,
			 * before each pulling of notifications to ensure that we only ever
			 * web-notify on new notifications and not newly loaded old
			 * notifications.
			 */
			webNotificationsThresholdId: 0,

			/** @type {number} */
			pollIntervalBase: 30000, // milliseconds
			/** @type {number} */
			pollIntervalCurrent: 30000, // milliseconds

			/** @type {number|null} */
			interval: null,
			pushEndpoints: null,

			open: false,
			hasOpened: false,

			/** Highest notification ID seen when the popup was last opened; items above this are "new" */
			lastOpenMaxId: 0,
			/** True for 5 s after all notifications are cleared — inbox zero celebration */
			showInboxZero: false,
			inboxZeroTimeout: null,
		}
	},

	computed: {
		showBrowserNotifications() {
			return this.backgroundFetching
				&& this.webNotificationsGranted
				&& this.userStatus !== 'dnd'
				&& this.tabId === this.lastTabId
		},

		emptyContentMessage() {
			if (this.webNotificationsGranted === null) {
				return t('notifications', 'Requesting browser permissions to show notifications')
			}

			if (this.hasThrottledPushNotifications) {
				return this.fairUsePolicyNotification.subject
			}

			return t('notifications', 'No notifications')
		},

		emptyContentDescription() {
			if (this.hasThrottledPushNotifications) {
				return this.fairUsePolicyNotification.message
			}

			return ''
		},
	},

	mounted() {
		this.tabId = getRequestToken() || ('' + Math.random())
		this._oldcount = 0

		this.checkWebNotificationPermissions()

		// Initial call to the notification endpoint
		this._fetch()

		const hasPush = listen('notify_notification', () => {
			this._fetchAfterNotifyPush()
		})
		if (hasPush) {
			console.debug('Has notify_push enabled, slowing polling to 15 minutes')
			this.pollIntervalBase = 15 * 60 * 1000
			this.hasNotifyPush = true
		}

		// set the polling interval after checking web push status
		// if web push may be configured
		if (webPushForBrowsersEnabled && this.webNotificationsGranted === true) {
			// We don't fetch on push if notify_push is enabled, to avoid concurrency fetch.
			// We could do the other way: fallback to notify_push only if we don't have
			// web push
			if (document.readyState === 'complete') {
				this._setWebPush()
			} else {
				window.addEventListener('load', this._setWebPush, { once: true })
			}
		} else {
			// Set up the background checker
			this._setPollingInterval(this.pollIntervalBase)
		}

		this._watchTabVisibility()
		subscribe('networkOffline', this.handleNetworkOffline)
		subscribe('networkOnline', this.handleNetworkOnline)
		subscribe('user_status:status.updated', this.userStatusUpdated)
	},

	beforeUnmount() {
		unsubscribe('user_status:status.updated', this.userStatusUpdated)
		unsubscribe('networkOffline', this.handleNetworkOffline)
		unsubscribe('networkOnline', this.handleNetworkOnline)
	},

	methods: {
		t,

		userStatusUpdated(state) {
			if (getCurrentUser().uid === state.userId) {
				this.userStatus = state.status
			}
		},

		async _setWebPush() {
			return setWebPush(
				// onActivated=
				(hasWebPush) => {
					if (hasWebPush) {
						console.debug('Has web push, slowing polling to 15 minutes')
						this.pollIntervalBase = 15 * 60 * 1000
					}
					// Set polling interval for the default or new value
					this._setPollingInterval(this.pollIntervalBase)
				},
				// onPush=
				() => {
					if (!this.hasNotifyPush) {
						this._fetchAfterWebPush()
					} else {
						console.debug('Has notify_push, no need to fetch from web push.')
					}
				},
			)
		},

		async onOpen() {
			this.hasOpened = true

			// Capture the current max ID before fetching so newly arrived items are marked "new"
			this.lastOpenMaxId = this.notifications.reduce((max, n) => Math.max(max, n.notificationId), 0)

			if (this.webNotificationsGranted === null) {
				this.requestWebNotificationPermissions()
					.then((granted) => {
						if (granted && webPushForBrowsersEnabled) {
							this._setWebPush()
						}
					})
			}

			await setCurrentTabAsActive(this.tabId)
			await this._fetch()
		},

		handleNetworkOffline() {
			console.debug('Network is offline, slowing down pollingInterval to ' + this.pollIntervalBase * 10)
			this._setPollingInterval(this.pollIntervalBase * 10)
		},

		handleNetworkOnline() {
			this._fetch()
			console.debug('Network is online, reseting pollingInterval to ' + this.pollIntervalBase)
			this._setPollingInterval(this.pollIntervalBase)
		},

		setupBackgroundFetcher() {
			if (sessionKeepAlive) {
				console.debug('Started background fetcher as session_keepalive is enabled')
				this.interval = window.setInterval(this._backgroundFetch.bind(this), this.pollIntervalCurrent)
			} else {
				console.debug('Did not start background fetcher as session_keepalive is off')
			}
		},

		onDismissAll() {
			// Clear right away so the animation starts without waiting for the server
			const notifications = this.notifications
			this.notifications = []
			this.celebrateInboxZero()
			const closeTimeout = setTimeout(() => {
				this.open = false
			}, 3_000) // confetti-burst animation length + a bit of extra time
			axios
				.delete(generateOcsUrl('apps/notifications/api/v2/notifications'))
				.then(() => setCurrentTabAsActive(this.tabId))
				.catch(() => {
					clearTimeout(closeTimeout)
					// Put them back, unless a fetch already did
					if (!this.notifications.length) {
						this.notifications = notifications
					}
					showError(t('notifications', 'Failed to dismiss all notifications'))
				})
		},

		onDismiss(notification, index) {
			// Remove right away so the animation starts without waiting for the server
			this.removeItem(index)
			axios
				.delete(generateOcsUrl('apps/notifications/api/v2/notifications/{id}', { id: notification.notificationId }))
				.then(() => setCurrentTabAsActive(this.tabId))
				.catch(() => {
					// Put it back, unless a fetch already did
					if (!this.notifications.some((n) => n.notificationId === notification.notificationId)) {
						this.notifications.splice(index, 0, notification)
					}
					showError(t('notifications', 'Failed to dismiss notification'))
				})
		},

		onBeforeLeave(el) {
			// Set a fixed height so it can animate to 0
			el.style.height = `${el.offsetHeight}px`
		},

		onRemove(index) {
			this.removeItem(index)
			setCurrentTabAsActive(this.tabId)
		},

		removeItem(index) {
			// Move focus to a neighboring notification before removing this one (focus-trap workaround)
			const neighbor = this.notifications[index + 1] || this.notifications[index - 1]
			this.itemRefs.get(neighbor?.notificationId)?.focus()
			this.notifications.splice(index, 1)
			if (this.notifications.length === 0) {
				this.celebrateInboxZero()
			}
		},

		celebrateInboxZero() {
			clearTimeout(this.inboxZeroTimeout)
			this.showInboxZero = true
			this.inboxZeroTimeout = setTimeout(() => {
				this.showInboxZero = false
			}, 5000)
		},

		/**
		 * Update the title to show * if there are new notifications
		 *
		 * @param {object} notifications The list of notifications
		 */
		_updateDocTitleOnNewNotifications(notifications) {
			if (notifications.length > this._oldcount) {
				this._oldcount = notifications.length
				if (this.backgroundFetching && document.hidden) {
					// If we didn't already highlight, store the title so we can restore on tab-view
					if (!document.title.startsWith('* ')) {
						document.title = '* ' + document.title
					}
				}
			}
		},

		/**
		 * Restore the title to remove a *
		 * Only restore title if it's still what we set it to,
		 * the Talk might have altered it.
		 */
		_restoreTitle() {
			if (document.title.startsWith('* ')) {
				document.title = document.title.substring(2)
			}
		},

		/**
		 * Performs the AJAX request to retrieve the notifications
		 */
		_fetchAfterNotifyPush() {
			this.backgroundFetching = true
			if (this.hasNotifyPush && this.tabId !== this.lastTabId) {
				console.debug('Deferring notification refresh from browser storage are notify_push event to give the last tab the chance to do it')
				setTimeout(() => {
					this._fetch()
				}, 5000)
			} else {
				console.debug('Refreshing notifications are notify_push event')
				this._fetch()
			}
		},

		/**
		 * Performs the AJAX request to retrieve the notifications
		 *
		 * Unlike with notify_push, we don't have to check if we are the last tab before
		 * fetching events. The service worker sends the event to only one tab, that may
		 * not be the last one
		 */
		_fetchAfterWebPush() {
			this.backgroundFetching = true
			console.debug('Refreshing notifications following web push event')
			this._fetch(true)
		},

		/**
		 * Performs the AJAX request to retrieve the notifications
		 *
		 * @param {bool} force Refresh the list of notifications right away
		 */
		async _fetch(force = false) {
			if (this.notifications.length && this.notifications[0].notificationId > this.webNotificationsThresholdId) {
				this.webNotificationsThresholdId = this.notifications[0].notificationId
			}

			const response = await getNotificationsData(this.tabId, this.lastETag, force || !this.backgroundFetching, this.hasNotifyPush)

			if (response.status === 204) {
				// 204 No Content - Intercept when no notifiers are there.
				console.debug('Fetching notifications but no content, slowing down polling to ' + this.pollIntervalBase * 10)
				this._setPollingInterval(this.pollIntervalBase * 10)
			} else if (response.status === 200) {
				this.userStatus = response.headers['x-nextcloud-user-status']
				this.lastETag = response.headers.etag
				this.lastTabId = response.tabId
				this.notifications = response.data
				this.processWebNotifications(response.data)
				console.debug('Got notification data, restoring default polling interval.')
				this._setPollingInterval(this.pollIntervalBase)
				this._updateDocTitleOnNewNotifications(this.notifications)

				if (!this.backgroundFetching && this.notifications.length) {
					this.webNotificationsThresholdId = this.notifications[0].notificationId
				}
			} else if (response.status === 304) {
				// 304 - Not modified
				this._setPollingInterval(this.pollIntervalBase)
			} else if (response.status === 503) {
				// 503 - Maintenance mode
				console.info('Slowing down notifications: instance is in maintenance mode.')
				this._setPollingInterval(this.pollIntervalBase * 10)
			} else if (response.status === 404) {
				// 404 - App disabled
				console.info('Slowing down notifications: app is disabled.')
				this._setPollingInterval(this.pollIntervalBase * 10)
			} else {
				console.info('Slowing down notifications: Status ' + response.status)
				this._setPollingInterval(this.pollIntervalBase * 10)
			}
		},

		_backgroundFetch() {
			this.backgroundFetching = true
			this._fetch()
		},

		_watchTabVisibility() {
			document.addEventListener('visibilitychange', this._visibilityChange, false)
		},

		_visibilityChange() {
			if (!document.hidden) {
				this._restoreTitle()
			}
		},

		_setPollingInterval(pollInterval) {
			if (this.interval && pollInterval === this.pollIntervalCurrent) {
				return
			}

			console.debug('Polling interval updated to ' + pollInterval)

			if (this.interval) {
				window.clearInterval(this.interval)
				this.interval = null
			}

			this.pollIntervalCurrent = pollInterval
			this.setupBackgroundFetcher()
		},

		/**
		 * The app was disabled or has no notifiers, so we can stop polling
		 * And hide the UI as well
		 *
		 * @param {boolean} temporary If false, the notification bell will be hidden
		 */
		_shutDownNotifications(temporary) {
			console.debug('Shutting down notifications ' + ((temporary) ? 'temporary' : 'bye'))
			if (this.interval) {
				window.clearInterval(this.interval)
				this.interval = null
			}
			this.shutdown = !temporary
		},

		/**
		 * Check if we can do web notifications
		 */
		checkWebNotificationPermissions() {
			if (!('Notification' in window)) {
				console.info('Browser does not support notifications')
				this.webNotificationsGranted = false
				return
			}

			if (window.Notification.permission === 'granted') {
				console.debug('Notifications permissions granted')
				this.webNotificationsGranted = true
				return
			}

			if (window.Notification.permission === 'denied') {
				console.debug('Notifications permissions denied')
				this.webNotificationsGranted = false
				return
			}

			if (!window.isSecureContext) {
				console.debug('Notifications require HTTPS')
				this.webNotificationsGranted = false
				return
			}

			console.info('Notifications permissions not yet requested')
			this.webNotificationsGranted = null
		},

		/**
		 * Check if we can do web notifications
		 */
		async requestWebNotificationPermissions() {
			if (this.webNotificationsGranted !== null) {
				return new Promise((resolve) => resolve(this.webNotificationsGranted))
			}

			console.info('Requesting notifications permissions')
			return window.Notification.requestPermission()
				.then((permissions) => {
					return this.webNotificationsGranted = permissions === 'granted'
				})
		},

		processWebNotifications(notifications) {
			notifications.forEach((notification) => {
				if (this.backgroundFetching) {
					// Can not rely on showBrowserNotifications because each tab should
					// be able to utilize the data from the notification in events.
					const event = { notification }
					emit('notifications:notification:received', event)
				}

				if (this.showBrowserNotifications && this.webNotificationsThresholdId < notification.notificationId) {
					createWebNotification(notification)
				}
			})
		},
	},
}
</script>

<style scoped lang="scss">
.notification-container {
	/* Prevent slide animation to go out of the div */
	overflow: hidden;

	&,
	& :deep(*),
	& :deep(*::before),
	& :deep(*::after) {
		box-sizing: border-box;
	}

	.notification-wrapper {
		display: flex;
		flex-direction: column;
		max-height: calc(100vh - 50px * 5);
		// Hide the horizontal overflow of the dismiss animation
		overflow-x: hidden;
		overflow-y: auto;
	}

	.notification-footer {
		display: flex;
		gap: var(--default-grid-baseline);
		padding: calc(2 * var(--default-grid-baseline));
		border-top: 1px solid var(--color-border);

		> :first-child {
			flex-shrink: 0;
		}
	}
}

.icon-alert-outline {
	background-size: 64px;
	width: 64px;
	height: 64px;
}

.fade-enter-active,
.fade-leave-active {
	transition: opacity var(--animation-quick) ease;
}

.fade-enter-from,
.fade-leave-to {
	opacity: 0;
}

.list-move,
.list-enter-active,
.list-leave-active {
	transition: all var(--animation-quick) ease;
}

.list-enter-from,
.list-leave-to {
	opacity: 0;
	transform: translateX(30px);
}

.list-leave-active {
	// Without this, flex shrinks it at once in the scrollable list
	flex-shrink: 0;
	overflow: hidden;
	pointer-events: none;
	// Slide out first, then close the gap
	transition:
		opacity var(--animation-quick) ease,
		transform var(--animation-quick) ease,
		height var(--animation-slow) ease var(--animation-quick),
		padding var(--animation-slow) ease var(--animation-quick),
		border-width var(--animation-slow) ease var(--animation-quick);
}

.list-leave-to {
	height: 0 !important;
	padding-block: 0 !important;
	border-width: 0 !important;
}
</style>
