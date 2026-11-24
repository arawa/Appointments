<template>
	<div id="srgdev-ncfp_guests">
		<NcTextField id="srgdev-ncfp_guests-input"
			v-model="search"
			class="guests__input"
			type="email"
			autocomplete="email"
			:label-outside="true"
			:placeholder="placeholder"
			:disabled="disabled"
			:error="searchError"
			:helper-text="searchError ? trInvalid : ''"
			:show-trailing-button="search.trim() !== ''"
			trailing-button-icon="arrowRight"
			:trailing-button-label="trAdd"
			@trailing-button-click="addFromSearch(false)"
			@keydown.native="onKeyDown"
			@focusout.native="addFromSearch(true)" />

		<ul v-if="emails.length > 0" class="guests__list">
			<li v-for="(email, index) in emails" :key="email">
				<NcChip :text="email"
					:no-close="disabled"
					:aria-label-close="trRemove + ' ' + email"
					@close="remove(index)">
					<template #icon>
						<!-- same colored initial as NcAvatar, without its heavy dependencies -->
						<span class="guests__initial" :style="{ backgroundColor: colors[email] }">
							{{ email.charAt(0).toUpperCase() }}
						</span>
					</template>
				</NcChip>
			</li>
		</ul>
		<!-- the emails are added to the submitted data by form.js ("formdata" event) -->
	</div>
</template>

<script>
import NcChip from '@nextcloud/vue/dist/Components/NcChip.js'
import NcTextField from '@nextcloud/vue/dist/Components/NcTextField.js'
import usernameToColor from '@nextcloud/vue/dist/Functions/usernameToColor.js'

const EMAIL_RE = /^[^\s@,;]+@[^\s@,;]+\.[^\s@,;]+$/
const SEPARATORS_RE = /[\s,;]+/

function isValidEmail(email) {
	return email.length <= 128 && EMAIL_RE.test(email)
}

export default {
	name: 'GuestsInput',
	components: {
		NcChip,
		NcTextField,
	},
	props: {
		disabled: {
			type: Boolean,
			default: false,
		},
		placeholder: {
			type: String,
			default: '',
		},
		initialSearch: {
			type: String,
			default: '',
		},
		trAdd: {
			type: String,
			required: true,
		},
		trRemove: {
			type: String,
			required: true,
		},
		trInvalid: {
			type: String,
			required: true,
		},
	},
	data() {
		return {
			search: this.initialSearch,
			searchError: false,
			emails: [],
			/** chip colors, computed once per email */
			colors: {},
		}
	},
	watch: {
		search(value) {
			this.searchError = false
			// pasted or typed list: "a@b.com, c@d.com"
			if (SEPARATORS_RE.test(value)) {
				const parts = value.split(SEPARATORS_RE)
				// the last part is still being typed
				const last = parts.pop()
				const typed = parts.filter(Boolean)
				const rest = typed.filter(p => !this.add(p))
				if (rest.length < typed.length) {
					// at least one address was added: keep only what is left
					this.search = [...rest, last].filter(Boolean).join(', ')
				}
			}
		},
	},
	methods: {
		/**
		 * @return {boolean} true when the email was added or is already in the list
		 */
		add(email) {
			email = email.trim()
			if (!isValidEmail(email)) {
				return false
			}
			const lc = email.toLowerCase()
			if (!this.emails.some(e => e.toLowerCase() === lc)) {
				const c = usernameToColor(email)
				this.$set(this.colors, email, `rgb(${c.r}, ${c.g}, ${c.b})`)
				this.emails.push(email)
			}
			return true
		},
		/**
		 * Adds the typed address
		 *
		 * @param {boolean} silent do not flag an invalid address (the user is leaving the field)
		 * @return {boolean} false when the field contains an invalid address
		 */
		addFromSearch(silent) {
			if (this.search.trim() === '') {
				return true
			}
			if (this.add(this.search)) {
				this.search = ''
				return true
			}
			this.searchError = !silent
			return false
		},
		remove(index) {
			this.emails.splice(index, 1)
		},
		/** Used by form.js when the page is restored from the bfcache */
		reset() {
			this.search = ''
			this.searchError = false
			this.emails = []
		},
		onKeyDown(e) {
			if (e.key === 'Enter') {
				// do not submit the form
				e.preventDefault()
				this.addFromSearch(false)
			}
		},
	},
}
</script>

<style scoped>
.guests__input {
	margin: 0;
}

.guests__list {
	display: flex;
	flex-wrap: wrap;
	gap: 6px;
	margin: 8px 0 0;
	padding: 0;
	list-style: none;
}

.guests__list li {
	max-width: 100%;
	margin: 0;
}

.guests__initial {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	width: 24px;
	height: 24px;
	border-radius: 50%;
	color: #fff;
	font-size: 12px;
	line-height: 1;
}
</style>
