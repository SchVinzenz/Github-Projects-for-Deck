<template>
	<slot v-if="!active" />
	<section v-else class="setup" aria-labelledby="setup-title">
		<div class="setup-header">
			<h2 id="setup-title">{{ tr('Set up synchronization') }}</h2>
			<button v-if="canCancel" class="deckghs-btn" :disabled="busy" @click="$emit('cancel')">{{ tr('Cancel') }}</button>
		</div>
		<ol class="progress-list" :aria-label="tr('Setup progress')">
			<li v-for="(label, i) in steps" :key="label" :aria-current="step === i ? 'step' : undefined" :class="{ complete: i < step }">
				<span class="marker">{{ i < step ? '✓' : i + 1 }}</span>
				<span>{{ tr(label) }}</span>
			</li>
		</ol>
		<h3 ref="heading" tabindex="-1">
			<span class="step-number">{{ step + 1 }} / {{ steps.length }}</span>
			{{ tr(headings[step]) }}
		</h3>
		<fieldset :disabled="busy" :aria-busy="busy">
			<template v-if="step === 0">
				<slot />
				<label v-if="serverConfigured && !connected" class="use-server">
					<input v-model="useServer" type="checkbox" />
					{{ tr('Use the configured GitHub App and enter the project manually') }}
				</label>
			</template>
			<template v-else-if="step === 1">
				<p v-if="!boards.length">{{ tr('Create a board in Deck or ask for access, then reload this page.') }}</p>
				<label v-else>{{ tr('Deck board') }}
					<select v-model="board">
						<option :value="0" disabled>{{ tr('Select …') }}</option>
						<option v-for="b in boards" :key="b.id" :value="b.id">{{ b.title }}</option>
					</select>
				</label>
			</template>
			<template v-else-if="step === 2">
				<p class="deckghs-muted">{{ tr('Choose a Deck board and a GitHub Project. GitHub repositories are not project mappings.') }}</p>
				<div v-if="manual" class="pair">
					<label>{{ tr('Project owner') }}<input v-model.trim="owner" :placeholder="tr('e.g. my-org')" /></label>
					<label>{{ tr('Project number') }}<input v-model.number="number" type="number" min="1" /></label>
				</div>
				<label v-else>GitHub Project
					<select v-model="projectId" :disabled="projectsLoading">
						<option value="" disabled>{{ projectsLoading ? tr('Loading projects …') : tr('Select …') }}</option>
						<option v-for="p in projects" :key="p.id" :value="p.id">{{ p.owner }} / {{ p.title }} (#{{ p.number }})</option>
					</select>
				</label>
				<p v-if="projectError && !manual" class="deckghs-note deckghs-note-warn">{{ projectError }}</p>
				<div v-if="connected" class="deckghs-actions">
					<button class="deckghs-btn" @click="manual = !manual">{{ manual ? tr('Back to project selection') : tr('Enter project manually') }}</button>
					<button v-if="!manual" class="deckghs-btn" :disabled="projectsLoading" @click="$emit('refresh')">{{ tr('Refresh projects') }}</button>
				</div>
			</template>
			<template v-else-if="step === 3">
				<div class="pair">
					<label>{{ tr('Direction') }}
						<select v-model="direction">
							<option value="both">{{ tr('Bidirectional') }}</option>
							<option value="deck_to_github">Deck → GitHub</option>
							<option value="github_to_deck">GitHub → Deck</option>
						</select>
					</label>
					<label v-if="direction !== 'github_to_deck'">{{ tr('Issue repository') }}
						<input v-model.trim="repository" list="deckghs-repositories" :placeholder="tr('owner/repository (empty = draft)')" />
					</label>
				</div>
				<p v-if="direction !== 'github_to_deck'" class="deckghs-muted">{{ tr('Leave the repository empty to create project drafts instead of issues.') }}</p>
				<p v-if="repositoryError && direction !== 'github_to_deck'" class="deckghs-note deckghs-note-warn">{{ repositoryError }}</p>
				<p v-if="config.title !== 'both' || config.description !== 'both'" class="deckghs-muted">{{ tr('New cards and drafts still copy the title and description when created.') }}</p>
				<div class="pair">
					<label v-for="(label, key) in fields" :key="key">{{ tr(label) }}
						<select v-model="config[key]">
							<option value="both">{{ tr('Follow board direction') }}</option>
							<option v-if="direction === 'both'" value="deck_to_github">Deck → GitHub</option>
							<option v-if="direction === 'both'" value="github_to_deck">GitHub → Deck</option>
							<option value="off">{{ tr('off') }}</option>
						</select>
					</label>
				</div>
				<p class="deckghs-muted">{{ tr('To sync assignees, link user accounts in the mapping after activation.') }}</p>
			</template>
			<template v-else>
				<dl>
					<dt>{{ tr('Deck board') }}</dt><dd>{{ boards.find(b => b.id === board)?.title }}</dd>
					<dt>GitHub Project</dt><dd>{{ project.owner }} #{{ project.number }} {{ project.title }}</dd>
					<dt>{{ tr('Direction') }}</dt><dd>{{ direction === 'both' ? tr('Bidirectional') : direction === 'deck_to_github' ? 'Deck → GitHub' : 'GitHub → Deck' }}</dd>
					<template v-if="payload.githubRepository"><dt>{{ tr('Issue repository') }}</dt><dd>{{ repository }}</dd></template>
					<template v-if="overrides.length">
						<dt>{{ tr('Field overrides') }}</dt>
						<dd><div v-for="[key, value] in overrides" :key="key">
							{{ tr(fields[key]) }} · {{ value === 'off' ? tr('off') : value === 'deck_to_github' ? 'Deck → GitHub' : 'GitHub → Deck' }}
						</div></dd>
					</template>
				</dl>
				<strong>{{ tr('Estimated changes') }} ({{ changes.length }})</strong>
				<template v-if="step === 4">
					<p class="deckghs-muted">{{ tr('No changes were made. This estimate excludes comments and individual field changes. Sync checks the data again.') }}</p>
					<ul class="changes">
						<li v-for="(change, i) in changes" :key="i">{{ actionLabel(change.action) }} · {{ change.title }}</li>
					</ul>
				</template>
				<p v-else class="deckghs-note deckghs-note-warn">{{ tr('Activation enables automatic sync. The next background run can change data. You can also start a sync manually.') }}</p>
			</template>
		</fieldset>
		<p v-if="error" class="deckghs-note deckghs-note-err" role="alert">{{ error }}</p>
		<div class="navigation">
			<button v-if="step" class="deckghs-btn" :disabled="busy" @click="go(step - 1)">{{ tr('Back') }}</button>
			<button class="deckghs-btn primary" :disabled="busy || !ready" @click="next">
				{{ busy ? tr('Loading …') : step === 5 ? tr('Activate synchronization') : step === 3 ? tr('Preview') : tr('Continue') }}
			</button>
		</div>
	</section>
</template>

<script setup>
import { computed, nextTick, reactive, ref, watch } from 'vue'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { tr } from '../l10n.js'

const props = defineProps({
	active: Boolean, serverConfigured: Boolean, connected: Boolean, canCancel: Boolean, projectsLoading: Boolean,
	boards: Array, projects: Array, projectError: String, repositoryError: String,
	fields: Object, actionLabel: Function,
})
const emit = defineEmits(['cancel', 'refresh', 'activated'])
const steps = ['Account', 'Board', 'Project', 'Fields', 'Preview', 'Activate']
const headings = ['Connect GitHub', 'Choose a Deck board', 'Choose a GitHub Project', 'Configure sync directions', 'Review the preview', 'Activate synchronization']
const step = ref(props.connected ? 1 : 0)
const heading = ref(null)
const busy = ref(false)
const error = ref('')
const board = ref(0)
const manual = ref(false)
const useServer = ref(false)
const owner = ref('')
const number = ref(null)
const projectId = ref('')
const project = computed(() => manual.value ? { owner: owner.value, number: number.value } : props.projects.find(p => p.id === projectId.value))
const direction = ref('both')
const repository = ref('')
const config = reactive(Object.fromEntries(Object.keys(props.fields).map(key => [key, 'both'])))
const overrides = computed(() => Object.entries(config).filter(([, value]) => value !== 'both'))
const changes = ref([])
const ready = computed(() => {
	if (!props.connected && !(props.serverConfigured && useServer.value)) return false
	if (step.value === 0) return true
	if (!board.value) return false
	if (step.value === 1) return true
	return project.value?.owner && Number.isInteger(project.value.number) && project.value.number > 0
})
const payload = computed(() => ({
	deckBoardId: board.value, githubOwner: project.value.owner, githubNumber: project.value.number,
	direction: direction.value, githubRepository: direction.value === 'github_to_deck' ? '' : repository.value,
	fieldConfig: { ...config },
}))
watch(direction, value => {
	if (value === 'both') return
	for (const key of Object.keys(config)) {
		if (config[key] !== 'off') config[key] = 'both'
	}
})
function go(index) {
	error.value = ''
	step.value = index
	nextTick(() => heading.value?.focus())
}
async function next() {
	if (busy.value || !ready.value) return
	if (step.value === 0 && !props.connected) manual.value = true
	if (![3, 5].includes(step.value)) return go(step.value + 1)
	busy.value = true
	error.value = ''
	const activate = step.value === 5
	try {
		const url = generateUrl('/apps/deckgithubsync/api/v1/' + (activate ? 'mappings' : 'mapping-preview'))
		const { data } = await axios.post(url, payload.value)
		if (activate) {
			emit('activated', data)
		} else {
			if (!Array.isArray(data.changes)) throw new Error()
			changes.value = data.changes
			go(4)
		}
	} catch (e) {
		error.value = e.response?.status === 429 ? tr('Too many requests. Please try again later.')
			: e.response?.data?.error || tr(activate ? 'Mapping could not be created. Check the GitHub Project.' : 'Preview failed.')
	} finally {
		busy.value = false
	}
}
</script>

<style scoped>
.setup { container-type: inline-size; }
.setup-header, .navigation { display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap; }
.setup-header h2 { font-size: 1.45em; font-weight: bold; margin: 0; }
.progress-list { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); margin: 24px 0; padding: 0; list-style: none; }
.progress-list li { position: relative; display: grid; justify-items: center; gap: 6px; color: var(--color-text-maxcontrast); font-size: .92em; }
.progress-list li:not(:last-child)::after { content: ''; position: absolute; inset-inline-start: calc(50% + 20px); top: 15px; width: calc(100% - 40px); height: 2px; background: var(--color-border); }
.progress-list li.complete::after { background: var(--color-primary-element); }
.marker { display: grid; place-items: center; width: 32px; height: 32px; border-radius: 50%; background: var(--color-background-hover); font-weight: bold; }
.complete .marker { color: var(--color-primary-element-light-text); background: var(--color-primary-element-light); }
.progress-list [aria-current] { color: var(--color-main-text); font-weight: bold; }
[aria-current] .marker { background: var(--color-primary-element); color: var(--color-primary-element-text); }
.setup h3 { margin: 0 0 14px; font-size: 1.2em; font-weight: bold; }
.step-number { margin-inline-end: 8px; color: var(--color-text-maxcontrast); font-size: .85em; font-weight: normal; }
fieldset { border: 0; margin: 0; padding: 0; min-width: 0; display: grid; gap: 14px; grid-template-columns: minmax(0, 1fr); }
label { display: grid; gap: 5px; min-width: 0; }
.pair { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 250px), 1fr)); gap: 12px 20px; }
.setup select, .setup input { box-sizing: border-box; width: 100%; max-width: 100%; min-width: 0; min-height: 44px; margin: 0; border-radius: var(--border-radius-large, 10px); padding-inline: 12px 28px; color: var(--color-main-text); background-color: var(--color-main-background); border: 1px solid var(--color-border-dark); }
.navigation { margin-top: 20px; padding-top: 16px; border-top: 1px solid var(--color-border); }
.navigation .primary { margin-inline-start: auto; }
dl { display: grid; grid-template-columns: auto 1fr; gap: 8px 18px; margin: 0; }
.setup dt, .setup dd { width: auto; margin: 0; padding: 0; text-align: start; line-height: 1.5; }
.setup dt { color: var(--color-text-maxcontrast); }
.setup .use-server { display: flex; align-items: center; gap: 8px; }
.setup .use-server input { width: 20px; min-height: 20px; }
dd { margin: 0; overflow-wrap: anywhere; }
.changes { max-height: 18rem; overflow: auto; overflow-wrap: anywhere; }
.changes li { padding: 8px 0; border-bottom: 1px solid var(--color-border); }
@container (max-width: 560px) {
	.progress-list li span + span { position: absolute; clip-path: inset(50%); }
	dl { grid-template-columns: minmax(0, 1fr); gap: 4px; }
	.setup dd { margin-bottom: 6px; }
}
</style>
