<!--
  - Copyright (c) 2021. The Recognize contributors.
  -
  - This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
  -->

<template>
	<div id="recognize">
		<figure v-if="loading" class="icon-loading loading" />
		<figure v-if="!loading && success" class="icon-checkmark success" />
		<NcSettingsSection :name="t('recognize', 'Status')">
			<NcNoteCard v-if="modelsDownloaded" show-alert type="success">
				{{ t('recognize', 'The machine learning models have been downloaded successfully.') }}
			</NcNoteCard>
			<NcNoteCard v-else-if="!modelsDownloaded" type="warning">
				{{ t('recognize', 'The machine learning models still need to be downloaded.') }}
				<template v-if="modelsDownloadScheduled">
					<br>
					{{ t('recognize', 'The download was scheduled and runs in the background. This page updates automatically when the models are available.') }}
				</template>
				<template v-else>
					<br>
					{{ t('recognize', 'The download is about 1.4 GB. You can also run {command} on the server terminal.', { command: 'occ recognize:download-models' }) }}
					<br><br>
					<button class="button" @click="onDownloadModels">
						{{ t('recognize', 'Download models') }}
					</button>
				</template>
			</NcNoteCard>
			<NcNoteCard v-if="tagsEnabled" show-alert type="success">
				{{ t('recognize', 'The systemtags app is enabled.') }}
			</NcNoteCard>
			<NcNoteCard v-else-if="!tagsEnabled" type="warning">
				{{ t('recognize', 'The systemtags app is currently disabled. Some features of this app will not work.') }}
			</NcNoteCard>
			<NcNoteCard v-if="!settings['taskprocessing.enabled'] && nodejs === false" type="warning">
				{{ t('recognize', 'Could not execute the Node.js binary. You may need to set the path to a working binary manually.') }}
			</NcNoteCard>
			<NcNoteCard v-if="cron !== undefined && cron !== 'cron'" type="error">
				{{ t('recognize', 'Background Jobs are not executed via cron. Recognize requires background jobs to be executed via cron.') }}
			</NcNoteCard>
			<template v-if="readyToClassify">
				<template v-if="settings['faces.enabled'] || settings['imagenet.enabled'] || settings['musicnn.enabled'] || settings['movinet.enabled']">
					<NcNoteCard show-alert type="success">
						{{ t('recognize', 'The app is installed and will automatically classify files in background processes.') }}
					</NcNoteCard>
				</template>
				<p v-else>
					{{ t('recognize', 'None of the tagging options below are currently selected. The app will currently do nothing.') }}
				</p>
			</template>
		</NcSettingsSection>
		<NcSettingsSection :name="t('recognize', 'How Recognize works')"
			:description="t('recognize', 'Files go through several stages before tags or people show up. The status boxes in the sections below refer to these stages.')">
			<ol class="recognize-steps">
				<li>
					<strong>{{ t('recognize', 'Queued files') }}</strong><br>
					{{ t('recognize', 'When a file is uploaded or changed, Recognize adds it to the queue of each enabled classifier that handles its file type (images, videos or audio). Files that already existed when you enabled a classifier are added by a crawl that runs in the background once. The number of queued files is the number of files waiting to be classified.') }}
				</li>
				<li>
					<strong>{{ t('recognize', 'Background jobs') }}</strong><br>
					{{ t('recognize', 'For each classifier and storage with queued files, Recognize schedules a Nextcloud background job. Every time cron runs, these jobs take a batch of files from the queue. The job removes itself once its queue is empty, so "Scheduled background jobs" should be above zero whenever files are queued.') }}
				</li>
				<li>
					<strong>{{ t('recognize', 'Classification') }}</strong><br>
					<template v-if="settings['taskprocessing.enabled']">
						{{ t('recognize', 'In TaskProcessing mode, the background jobs do not classify files themselves. They hand each file over to Nextcloud TaskProcessing as a task, which is then processed by a TaskProcessing provider such as the recognize_backend ExApp. The "TaskProcessing tasks" numbers show how many of these tasks are waiting or running. Once a task finishes, Recognize stores its results.') }}
					</template>
					<template v-else>
						{{ t('recognize', 'The background jobs run the machine learning models locally, using Node.js and TensorFlow, on the batch of files they took from the queue.') }}
					</template>
					{{ t('recognize', 'Object, landmark, music genre and action results are stored as tags on the file. Detected faces are stored separately for the next step.') }}
				</li>
				<li>
					<strong>{{ t('recognize', 'Face clustering') }}</strong><br>
					{{ t('recognize', 'A separate background job per user groups that user\'s detected faces into people, which then show up in the Photos app. Clustering only starts once a user has at least 120 detected faces. "Faces left to cluster" counts detected faces that have not been assigned to a person yet.') }}
				</li>
			</ol>
		</NcSettingsSection>
		<NcSettingsSection :name="t('recognize', 'Classifier backend')">
			<NcNoteCard v-if="recognizeBackendInstalled" type="success">
				{{ t('recognize', 'The recognize_backend ExApp is installed; TaskProcessing mode is recommended.') }}
			</NcNoteCard>
			<NcNoteCard v-else-if="settings['taskprocessing.enabled']" type="warning">
				{{ t('recognize', 'TaskProcessing mode is enabled, but no recognize_backend ExApp was detected. Make sure a TaskProcessing provider for the recognize task types is installed and enabled.') }}
			</NcNoteCard>
			<p>
				<NcCheckboxRadioSwitch v-model="settings['taskprocessing.enabled']" type="switch" @update:model-value="onChange">
					{{ t('recognize', 'Use Nextcloud TaskProcessing for classification') }}
				</NcCheckboxRadioSwitch>
			</p>
			<NcNoteCard v-if="faceEmbeddingMismatch" type="warning">
				{{ settings['taskprocessing.enabled']
					? t('recognize', 'The existing face detections were created with the local face recognition model, which is incompatible with the face recognition model used in TaskProcessing mode. Faces detected by the two models cannot be grouped into the same people.')
					: t('recognize', 'The existing face detections were created in TaskProcessing mode, which uses a face recognition model that is incompatible with the local one. Faces detected by the two models cannot be grouped into the same people.') }}
				{{ t('recognize', 'Use "Reset faces" below and then "Rescan all files" to detect all faces again with the selected backend. Note that this deletes all people and the names users have given them.') }}
			</NcNoteCard>
			<p>
				{{ t('recognize', 'When enabled, Recognize hands files off to a Nextcloud TaskProcessing provider (typically the recognize_backend ExApp) instead of running TensorFlow locally. Hardware checks and Node.js / FFmpeg requirements no longer apply in this mode.') }}
			</p>
		</NcSettingsSection>
		<NcSettingsSection :name="t('recognize', 'Face recognition')">
			<template v-if="settings['faces.enabled']">
				<NcNoteCard v-if="settings['faces.status'] === true" show-alert type="success">
					{{ t('recognize', 'Face recognition is working. ') }}
				</NcNoteCard>
				<NcNoteCard v-else-if="settings['faces.status'] === false" show-alert type="error">
					{{ t('recognize', 'An error occurred during face recognition, please check the Nextcloud logs.') }}
				</NcNoteCard>
				<NcNoteCard v-else type="warning">
					{{ t('recognize', 'Waiting for status reports on face recognition. If this message persists beyond 15 minutes, please check the Nextcloud logs.') }}
				</NcNoteCard>
				<NcNoteCard v-if="countQueued" type="info">
					{{ t('recognize', 'Face recognition:') }} {{ countQueued.faces }} {{ t('recognize', 'Queued files') }}, {{ t('recognize', 'Last classification: ') }} {{ showDate(settings['faces.lastFile']) }}<span v-if="facesJobs">, {{ t('recognize', 'Scheduled background jobs: ') }} {{ facesJobs.scheduled }}, {{ facesJobs.lastRun ? t('recognize', 'Last background job execution: ') + showDate(facesJobs.lastRun) : '' }}</span><span v-if="settings['taskprocessing.enabled'] && facesTpStats">, {{ t('recognize', 'TaskProcessing tasks: ') }} {{ facesTpStats.scheduled }} {{ t('recognize', 'scheduled') }}, {{ facesTpStats.running }} {{ t('recognize', 'running') }}</span>
				</NcNoteCard>
				<NcNoteCard v-if="countQueued && countQueued.faces && facesJobs && !facesJobs.scheduled" show-alert type="error">
					{{ t('recognize', 'There are queued files in the face recognition queue but no background job is scheduled to process them.') }}
				</NcNoteCard>
				<NcNoteCard v-if="countQueued" type="info">
					{{ t('recognize', 'Face clustering:') }} {{ countQueued.clusterFaces }} {{ t('recognize', 'faces left to cluster') }}, {{ t('recognize', 'Last clustering run: ') }} {{ showDate(settings['clusterFaces.lastRun']) }}<span v-if="clusterFacesJobs">, {{ t('recognize', 'Scheduled background jobs: ') }} {{ clusterFacesJobs.scheduled }}, {{ clusterFacesJobs.lastRun ? t('recognize', 'Last background job execution: ') + showDate(clusterFacesJobs.lastRun) : '' }}</span><br>
					<small>{{ t('recognize', 'A minimum of 120 faces per user is necessary for clustering to kick in') }}</small>
				</NcNoteCard>
			</template>
			<p>
				<NcCheckboxRadioSwitch v-model="settings['faces.enabled']" type="switch" @update:model-value="onChange">
					{{ t('recognize', 'Enable face recognition (groups photos by faces that appear in them; UI is in the photos app)') }}
				</NcCheckboxRadioSwitch>
				<NcTextField v-if="!settings['taskprocessing.enabled']"
					:disabled="!settings['faces.enabled']"
					v-model="settings['faces.batchSize']"
					:label-visible="true"
					:label="t('recognize', 'The number of files to process per job run (A job will be scheduled every 5 minutes; For normal operation ~500 or more, in WASM mode ~50 is recommended)')"
					:title="t('recognize', 'The number of files to process per job run (A job will be scheduled every 5 minutes; For normal operation ~500 or more, in WASM mode ~50 is recommended)')"
					@update:model-value="onChange" />
				<NcTextField :disabled="!settings['faces.enabled']"
					v-model="settings['clusterFaces.concurrency']"
					type="number"
					:min="1"
					:step="1"
					:label-visible="true"
					:label="t('recognize', 'The maximum number of face clustering processes to run at the same time (Each one can take up to the PHP memory limit)')"
					:title="t('recognize', 'The maximum number of face clustering processes to run at the same time (Each one can take up to the PHP memory limit)')"
					@update:model-value="onChange" />
			</p>
			<p>
				<NcCheckboxRadioSwitch v-model="settings['faces.contactLinking']"
					:disabled="!settings['faces.enabled']"
					type="switch"
					@update:model-value="onChange">
					{{ t('recognize', 'Link recognized people to contacts automatically (compares the photos of contacts with the recognized faces once a day; links can be changed in the Photos and Contacts apps)') }}
				</NcCheckboxRadioSwitch>
				<NcNoteCard v-if="settings['faces.enabled'] && settings['faces.contactLinking'] && settings['taskprocessing.enabled']" type="info">
					{{ t('recognize', 'With the TaskProcessing backend, contact photos are handed over for analysis in a hidden folder ".recognize-contact-photos" in the home folder of each user. They are deleted again once they are analyzed.') }}
				</NcNoteCard>
			</p>
		</NcSettingsSection>
		<NcSettingsSection :name="t('recognize', 'Object detection & landmark recognition')">
			<template v-if="settings['imagenet.enabled']">
				<NcNoteCard v-if="settings['imagenet.status'] === true" show-alert type="success">
					{{ t('recognize', 'Object recognition is working.') }}
				</NcNoteCard>
				<NcNoteCard v-else-if="settings['imagenet.status'] === false" show-alert type="error">
					{{ t('recognize', 'An error occurred during object recognition, please check the Nextcloud logs.') }}
				</NcNoteCard>
				<NcNoteCard v-else type="warning">
					{{ t('recognize', 'Waiting for status reports on object recognition. If this message persists beyond 15 minutes, please check the Nextcloud logs.') }}
				</NcNoteCard>
				<NcNoteCard v-if="countQueued" type="info">
					{{ t('recognize', 'Object recognition:') }} {{ countQueued.imagenet }} {{ t('recognize', 'Queued files') }}, {{ t('recognize', 'Last classification: ') }} {{ showDate(settings['imagenet.lastFile']) }}<span v-if="imagenetJobs">, {{ t('recognize', 'Scheduled background jobs: ') }} {{ imagenetJobs.scheduled }}, {{ imagenetJobs.lastRun ? t('recognize', 'Last background job execution: ') + showDate(imagenetJobs.lastRun) : '' }}</span><span v-if="settings['taskprocessing.enabled'] && imagenetTpStats">, {{ t('recognize', 'TaskProcessing tasks: ') }} {{ imagenetTpStats.scheduled }} {{ t('recognize', 'scheduled') }}, {{ imagenetTpStats.running }} {{ t('recognize', 'running') }}</span>
				</NcNoteCard>
				<NcNoteCard v-if="countQueued && countQueued.imagenet && imagenetJobs && !imagenetJobs.scheduled" show-alert type="error">
					{{ t('recognize', 'There are queued files in the object detection queue but no background job is scheduled to process them.') }}
				</NcNoteCard>
			</template>
			<template v-if="settings['landmarks.enabled']">
				<NcNoteCard v-if="settings['landmarks.status'] === true" show-alert type="success">
					{{ t('recognize', 'Landmark recognition is working.') }}
				</NcNoteCard>
				<NcNoteCard v-else-if="settings['landmarks.status'] === false" show-alert type="error">
					{{ t('recognize', 'An error occurred during landmark recognition, please check the Nextcloud logs.') }}
				</NcNoteCard>
				<NcNoteCard v-else type="warning">
					{{ t('recognize', 'Waiting for status reports on landmark recognition. If this message persists beyond 15 minutes, please check the Nextcloud logs.') }}
				</NcNoteCard>
				<NcNoteCard v-if="countQueued" type="info">
					{{ t('recognize', 'Landmark recognition:') }} {{ countQueued.landmarks }} {{ t('recognize', 'Queued files') }}, {{ t('recognize', 'Last classification: ') }} {{ showDate(settings['landmarks.lastFile']) }}<span v-if="landmarksJobs">, {{ t('recognize', 'Scheduled background jobs: ') }} {{ landmarksJobs.scheduled }}, {{ landmarksJobs.lastRun ? t('recognize', 'Last background job execution: ') + showDate(landmarksJobs.lastRun) : '' }}</span>
				</NcNoteCard>
				<NcNoteCard v-if="countQueued && countQueued.landmarks && landmarksJobs && !landmarksJobs.scheduled" show-alert type="error">
					{{ t('recognize', 'There are queued files in the landmarks queue but no background job is scheduled to process them.') }}
				</NcNoteCard>
			</template>

			<p>
				<NcCheckboxRadioSwitch v-model="settings['imagenet.enabled']" type="switch" @update:model-value="onChange">
					{{ t('recognize', 'Enable object recognition (e.g. food, vehicles, landscapes)') }}
				</NcCheckboxRadioSwitch>
				<NcTextField v-if="!settings['taskprocessing.enabled']"
					:disabled="!settings['imagenet.enabled']"
					v-model="settings['imagenet.batchSize']"
					:label-visible="true"
					:label="t('recognize', 'The number of files to process per job run (A job will be scheduled every 5 minutes; For normal operation ~100 or more, in WASM mode ~20 is recommended)')"
					:title="t('recognize', 'The number of files to process per job run (A job will be scheduled every 5 minutes; For normal operation ~100 or more, in WASM mode ~20 is recommended)')"
					@update:model-value="onChange" />
			</p>
			<p>&nbsp;</p>
			<p>
				<NcCheckboxRadioSwitch v-model="settings['landmarks.enabled']"
					type="switch"
					:disabled="!settings['imagenet.enabled']"
					@update:model-value="onChange">
					{{ t('recognize', 'Enable landmark recognition (e.g. Eiffel Tower, Golden Gate Bridge)') }}
				</NcCheckboxRadioSwitch>
				<NcTextField v-if="!settings['taskprocessing.enabled']"
					:disabled="!settings['imagenet.enabled'] || !settings['landmarks.enabled']"
					v-model="settings['landmarks.batchSize']"
					:label-visible="true"
					:label="t('recognize', 'The number of files to process per job run (A job will be scheduled every 5 minutes; For normal operation ~100 or more, in WASM mode ~20 is recommended)')"
					:title="t('recognize', 'The number of files to process per job run (A job will be scheduled every 5 minutes; For normal operation ~100 or more, in WASM mode ~20 is recommended)')"
					@update:model-value="onChange" />
			</p>
		</NcSettingsSection>
		<NcSettingsSection :name="t('recognize', 'Audio tagging')">
			<template v-if="settings['musicnn.enabled']">
				<NcNoteCard v-if="settings['musicnn.status'] === true" show-alert type="success">
					{{ t('recognize', 'Audio recognition is working.') }}
				</NcNoteCard>
				<NcNoteCard v-else-if="settings['musicnn.status'] === false" show-alert type="error">
					{{ t('recognize', 'An error occurred during audio recognition, please check the Nextcloud logs.') }}
				</NcNoteCard>
				<NcNoteCard v-else type="warning">
					{{ t('recognize', 'Waiting for status reports on audio recognition. If this message persists beyond 15 minutes, please check the Nextcloud logs.') }}
				</NcNoteCard>
				<NcNoteCard v-if="countQueued" type="info">
					{{ t('recognize', 'Music genre recognition:') }} {{ countQueued.musicnn }} {{ t('recognize', 'Queued files') }}, {{ t('recognize', 'Last classification: ') }} {{ showDate(settings['musicnn.lastFile']) }}<span v-if="musicnnJobs">, {{ t('recognize', 'Scheduled background jobs: ') }} {{ musicnnJobs.scheduled }}, {{ musicnnJobs.lastRun ? t('recognize', 'Last background job execution: ') + showDate(musicnnJobs.lastRun) : '' }}</span><span v-if="settings['taskprocessing.enabled'] && musicnnTpStats">, {{ t('recognize', 'TaskProcessing tasks: ') }} {{ musicnnTpStats.scheduled }} {{ t('recognize', 'scheduled') }}, {{ musicnnTpStats.running }} {{ t('recognize', 'running') }}</span>
				</NcNoteCard>
				<NcNoteCard v-if="countQueued && countQueued.musicnn && musicnnJobs && !musicnnJobs.scheduled" show-alert type="error">
					{{ t('recognize', 'There are queued files but no background job is scheduled to process them.') }}
				</NcNoteCard>
			</template>
			<p>
				<NcCheckboxRadioSwitch v-model="settings['musicnn.enabled']" type="switch" @update:model-value="onChange">
					{{ t('recognize', 'Enable music genre recognition (e.g. pop, rock, folk, metal, new age)') }}
				</NcCheckboxRadioSwitch>
				<NcTextField v-if="!settings['taskprocessing.enabled']"
					:disabled="!settings['musicnn.enabled']"
					v-model="settings['musicnn.batchSize']"
					:label-visible="true"
					:label="t('recognize', 'The number of files to process per job run (A job will be scheduled every 5 minutes; For normal operation ~100 or more, in WASM mode ~20 is recommended)')"
					:title="t('recognize', 'The number of files to process per job run (A job will be scheduled every 5 minutes; For normal operation ~100 or more, in WASM mode ~20 is recommended)')"
					@update:model-value="onChange" />
			</p>
		</NcSettingsSection>
		<NcSettingsSection :name="t('recognize', 'Video tagging')">
			<template v-if="settings['movinet.enabled']">
				<NcNoteCard v-if="settings['movinet.status'] === true" show-alert type="success">
					{{ t('recognize', 'Video recognition is working.') }}
				</NcNoteCard>
				<NcNoteCard v-else-if="settings['movinet.status'] === false" show-alert type="error">
					{{ t('recognize', 'An error occurred during video recognition, please check the Nextcloud logs.') }}
				</NcNoteCard>
				<NcNoteCard v-else type="warning">
					{{ t('recognize', 'Waiting for status reports on video recognition. If this message persists beyond 15 minutes, please check the Nextcloud logs.') }}
				</NcNoteCard>
				<NcNoteCard v-if="countQueued" type="info">
					{{ t('recognize', 'Video recognition:') }} {{ countQueued.movinet }} {{ t('recognize', 'Queued files') }}, {{ t('recognize', 'Last classification: ') }} {{ showDate(settings['movinet.lastFile']) }}<span v-if="movinetJobs">, {{ t('recognize', 'Scheduled background jobs: ') }} {{ movinetJobs.scheduled }}, {{ movinetJobs.lastRun ? t('recognize', 'Last background job execution: ') + showDate(movinetJobs.lastRun) : '' }}</span><span v-if="settings['taskprocessing.enabled'] && movinetTpStats">, {{ t('recognize', 'TaskProcessing tasks: ') }} {{ movinetTpStats.scheduled }} {{ t('recognize', 'scheduled') }}, {{ movinetTpStats.running }} {{ t('recognize', 'running') }}</span>
				</NcNoteCard>
				<NcNoteCard v-if="countQueued && countQueued.movinet && movinetJobs && !movinetJobs.scheduled" show-alert type="error">
					{{ t('recognize', 'There are queued files but no background job is scheduled to process them.') }}
				</NcNoteCard>
			</template>
			<p>
				<NcCheckboxRadioSwitch v-model="settings['movinet.enabled']"
					type="switch"
					:disabled="!settings['taskprocessing.enabled'] && (platform !== 'x86_64' || settings['tensorflow.purejs']) && !settings['movinet.enabled']"
					@update:model-value="onChange">
					{{ t('recognize', 'Enable human action recognition (e.g. arm wrestling, dribbling basketball, hula hooping)') }}
				</NcCheckboxRadioSwitch>
				<NcTextField v-if="!settings['taskprocessing.enabled']"
					:disabled="!settings['movinet.enabled']"
					v-model="settings['movinet.batchSize']"
					:label-visible="true"
					:label="t('recognize', 'The number of files to process per job run (A job will be scheduled every 5 minutes; For normal operation ~20 or more, in WASM mode ~5 is recommended)')"
					:title="t('recognize', 'The number of files to process per job run (A job will be scheduled every 5 minutes; For normal operation ~20 or more, in WASM mode ~5 is recommended)')"
					@update:model-value="onChange" />
			</p>
		</NcSettingsSection>
		<NcSettingsSection :name="t('recognize', 'Maintenance')"
			:description="t('recognize', 'None of these actions classify files immediately. Classification always happens in background jobs, as described in \'How Recognize works\' above.')">
			<h3>{{ t('recognize', 'Rescan all files') }}</h3>
			<p>{{ t('recognize', 'Adds all supported files of all users to the queues of the enabled classifiers again, so that every file is classified anew, including files that have been classified before. Existing tags and faces are kept.') }}</p>
			<p>{{ t('recognize', 'This first empties the current queues and removes Recognize\'s pending background jobs. It then schedules a background job that starts one crawl job per storage. Over the next cron runs, the crawl jobs fill the queues and the classifier background jobs work through them. Depending on the number of files, it can take a while until the queue counts go up.') }}</p>
			<p>{{ t('recognize', 'You do not need this after enabling a classifier, because existing files are then crawled automatically. It is useful if files were missed, or after resetting tags or faces. Terminal equivalent: {command}', { command: 'occ recognize:recrawl' }) }}</p>
			<button class="button" @click="onRescan">
				{{ t('recognize', 'Rescan all files') }}
			</button>

			<h3>{{ t('recognize', 'Clear queues and background jobs') }}</h3>
			<p>{{ t('recognize', 'Empties all classifier queues and removes all of Recognize\'s scheduled background jobs (crawling, classification and face clustering), which stops all background processing that is currently pending. Existing tags and faces are kept.') }}</p>
			<p>{{ t('recognize', 'Files that are uploaded or changed afterwards are queued again as usual. This is useful before running the full classification in the terminal with {command}, so that background jobs do not interfere.', { command: 'occ recognize:classify' }) }}</p>
			<button class="button" @click="onClearJobs">
				{{ t('recognize', 'Clear queues and background jobs') }}
			</button>

			<h3>{{ t('recognize', 'Reset tags') }}</h3>
			<p>{{ t('recognize', 'Removes the tags that Recognize assigns (objects, landmarks, music genres and actions) from all files that it has classified so far. Faces are not affected.') }}</p>
			<p>{{ t('recognize', 'Files are not classified again automatically. Use "Rescan all files" afterwards if you want them to be tagged again. The tags themselves remain in the system even if no file uses them anymore; you can delete unused tags with {command}. Terminal equivalent: {command2}', { command: 'occ recognize:cleanup-tags', command2: 'occ recognize:reset-tags' }) }}</p>
			<button class="button" @click="onReset">
				{{ t('recognize', 'Reset tags for classified files') }}
			</button>

			<h3>{{ t('recognize', 'Reset faces') }}</h3>
			<p>{{ t('recognize', 'Deletes all detected faces and all people (face clusters) of all users, including the names users have given to people. This cannot be undone.') }}</p>
			<p>{{ t('recognize', 'Faces are not detected again automatically. Use "Rescan all files" afterwards to detect faces again. If you only want to redo the grouping into people and keep the detected faces, use {command} in the terminal instead. Terminal equivalent: {command2}', { command: 'occ recognize:reset-face-clusters', command2: 'occ recognize:reset-faces' }) }}</p>
			<button class="button" @click="onResetFaces">
				{{ t('recognize', 'Reset faces for classified files') }}
			</button>
		</NcSettingsSection>
		<NcSettingsSection v-if="!settings['taskprocessing.enabled']" :name="t('recognize', 'Resource usage') ">
			<p>{{ t('recognize', 'By default all available CPU cores will be used which may put your system under considerable load. To avoid this, you can limit the amount of CPU Cores used. (Note: In WASM mode, currently only 1 core can be used at all times.)') }}</p>
			<p>
				<NcTextField v-model="settings['tensorflow.cores']"
					type="number"
					:min="0"
					:step="1"
					:max="32"
					:label="t('recognize', 'Number of CPU Cores (0 for no limit)')"
					:label-visible="true"
					@update:model-value="onChange" />
			</p>
			<p>&nbsp;</p>
			<p>{{ t('recognize', 'By default, recognize will only ever run one classifier process at a time. If you have a lot of resources available and want to run as many processes in parallel as possible, you can turn on concurrency here.') }}</p>
			<p>
				<NcCheckboxRadioSwitch v-model="settings['concurrency.enabled']"
					type="switch"
					@update:model-value="onChange">
					{{ t('recognize', 'Enable unlimited concurrency of classifier processes') }}
				</NcCheckboxRadioSwitch>
			</p>
		</NcSettingsSection>
		<NcSettingsSection :name="t('recognize', 'Excluded folders')">
			<p>{{ t('recognize', 'Folder names that Recognize should not scan, at any depth. This is useful for system folders where no .nomedia file can be created, such as ZFS snapshots (.zfs) or SMB recycle bins (.recycle). Changing this setting does not delete existing tags and faces; use the marker files described above to remove existing results. Note that moving files into an excluded folder removes their results, as with .nomedia.') }}</p>
			<p>
				<NcTextField v-model="settings['ignore.excludedFolders']"
					:label-visible="true"
					:label="t('recognize', 'Excluded folder names (comma-separated)')"
					:placeholder="'.recycle, .zfs'"
					@update:model-value="onChange" />
			</p>
		</NcSettingsSection>
		<NcSettingsSection v-if="!settings['taskprocessing.enabled']" :name="t('recognize', 'TensorFlow WASM mode')">
			<p v-if="avx === undefined || platform === undefined || musl === undefined">
				<span class="icon-loading-small" />&nbsp;&nbsp;&nbsp;&nbsp;{{ t('recognize', 'Checking CPU') }}
			</p>
			<NcNoteCard v-else-if="avx === null || platform === null || musl === null" type="warning">
				{{ t('recognize', 'Could not check whether your machine supports native TensorFlow operation. Make sure your OS has GNU lib C, your CPU supports AVX instructions and you are running on x86. If one of these things is not the case, you will need to run in WASM mode.') }}
			</NcNoteCard>
			<NcNoteCard v-else-if="avx && platform === 'x86_64' && !musl" type="success">
				{{ t('recognize', 'Your machine supports native TensorFlow operation, you do not need WASM mode.') }}
			</NcNoteCard>
			<template v-else>
				<p>
					{{ t('recognize', 'WASM mode was activated automatically, because your machine does not support native TensorFlow operation:') }}
				</p>
				<ul>
					<li v-for="reason in pureJSReasons" :key="reason">
						{{ reason }}
					</li>
				</ul>
			</template>
			<p>
				<NcCheckboxRadioSwitch v-model="settings['tensorflow.purejs']" type="switch" @update:model-value="onChange">
					{{ t('recognize', 'Enable WASM mode') }}
				</NcCheckboxRadioSwitch>
			</p>
			<p>
				{{ t('recognize', 'Recognize uses TensorFlow for running the machine learning models. Not all installations support TensorFlow, either because the CPU does not support AVX instructions, or because the platform is not x86 (ie. on a Raspberry Pi, which is ARM), or because the Operating System that your Nextcloud runs on (when using docker, then that is the OS within the docker image) does not come with GNU lib C (for example Alpine Linux, which is also used by Nextcloud AIO). In most cases, even if your installation does not support native TensorFlow operation, you can still run TensorFlow using WebAssembly (WASM) in Node.js. This is somewhat slower but still works.') }}
			</p>
		</NcSettingsSection>
		<NcSettingsSection v-if="!settings['taskprocessing.enabled']" :name="t('recognize', 'TensorFlow GPU mode')">
			<p>
				<NcCheckboxRadioSwitch v-model="settings['tensorflow.gpu']"
					type="switch"
					:disabled="settings['tensorflow.purejs']"
					@update:model-value="onChange">
					{{ t('recognize', 'Enable GPU mode') }}
				</NcCheckboxRadioSwitch>
			</p>
			<p>
				{{ t('recognize', 'Like most machine learning models, Recognize will run even faster when using a GPU. Setting this up is non-trivial but works well when everything is setup correctly.') }}
			</p>
			<p>
				<a href="https://github.com/nextcloud/recognize/wiki/GPU-mode">{{ t('recognize', 'Learn how to setup GPU mode with Recognize') }}</a>
			</p>
		</NcSettingsSection>
		<NcSettingsSection v-if="!settings['taskprocessing.enabled']" :name="t('recognize', 'Node.js')">
			<p v-if="nodejs === undefined">
				<span class="icon-loading-small" />&nbsp;&nbsp;&nbsp;&nbsp;{{ t('recognize', 'Checking Node.js') }}
			</p>
			<NcNoteCard v-else-if="nodejs === false" type="warning">
				{{ t('recognize', 'Could not execute the Node.js binary. You may need to set the path to a working binary manually.') }}
			</NcNoteCard>
			<NcNoteCard v-else type="success">
				{{ t('recognize', 'Node.js {version} binary was installed successfully.', { version: nodejs }) }}
			</NcNoteCard>
			<p v-if="libtensorflow === undefined || wasmtensorflow === undefined || gputensorflow === undefined">
				<span class="icon-loading-small" />&nbsp;&nbsp;&nbsp;&nbsp;{{ t('recognize', 'Checking libtensorflow') }}
			</p>
			<template v-if="settings['tensorflow.purejs'] === false">
				<NcNoteCard v-if="nodejs !== false && libtensorflow === false" type="warning">
					{{ t('recognize', 'Could not load libtensorflow in Node.js. You can try to manually install libtensorflow or run in WASM mode.') }}
				</NcNoteCard>
				<NcNoteCard v-else-if="nodejs !== false && libtensorflow === true && settings['tensorflow.gpu'] === true && gputensorflow === false" type="warning">
					{{ t('recognize', 'Successfully loaded libtensorflow in Node.js, but couldn\'t load GPU. Make sure CUDA Toolkit and cuDNN are installed and accessible, or turn off GPU mode.') }}
				</NcNoteCard>
				<NcNoteCard v-else-if="settings['tensorflow.gpu'] === false && libtensorflow === true" type="success">
					{{ t('recognize', 'Libtensorflow was loaded successfully into Node.js.') }}
				</NcNoteCard>
				<NcNoteCard v-else-if="libtensorflow === true" type="success">
					{{ t('recognize', 'Libtensorflow was loaded successfully into Node.js.') }}
				</NcNoteCard>
			</template>
			<template v-else>
				<NcNoteCard v-if="nodejs !== false && wasmtensorflow === false" type="warning">
					{{ t('recognize', 'Could not load TensorFlow WASM in Node.js. Something is wrong with your setup.') }}
				</NcNoteCard>
				<NcNoteCard v-else-if="wasmtensorflow === true" type="success">
					{{ t('recognize', 'TensorFlow WASM was loaded successfully into Node.js.') }}
				</NcNoteCard>
			</template>
			<p>
				{{ t('recognize', 'If the shipped Node.js binary doesn\'t work on your system for some reason you can set the path to a custom node.js binary. Currently supported is Node v20.9 and newer v20 releases.') }}
			</p>
			<p>
				<NcTextField v-model="settings['node_binary']" @update:model-value="onChange" />
			</p>
			<p>{{ t('recognize', 'For Nextcloud Snap users, you need to adjust this path to point to the snap\'s "current" directory as the pre-configured path will change with each update. For example, set it to "/var/snap/nextcloud/current/nextcloud/extra-apps/recognize/bin/node" instead of "/var/snap/nextcloud/9337974/nextcloud/extra-apps/recognize/bin/node"') }}</p>
		</NcSettingsSection>
		<NcSettingsSection v-if="!settings['taskprocessing.enabled']" :name="t('recognize', 'FFMPEG')">
			<p v-if="ffmpeg === undefined">
				<span class="icon-loading-small" />&nbsp;&nbsp;&nbsp;&nbsp;{{ t('recognize', 'Checking FFmpeg') }}
			</p>
			<NcNoteCard v-else-if="ffmpeg === false" type="warning">
				{{ t('recognize', 'Could not execute the FFmpeg binary. You may need to set the path to a working binary manually.') }}
			</NcNoteCard>
			<NcNoteCard v-else type="success">
				{{ t('recognize', 'FFmpeg {version} binary was installed successfully.', { version: ffmpeg }) }}
			</NcNoteCard>
			<p>
				{{ t('recognize', 'If the shipped FFmpeg binary doesn\'t work on your system for some reason you can set the path to a custom FFmpeg binary.') }}
			</p>
			<p>
				<NcTextField v-model="settings['ffmpeg_binary']" @update:model-value="onChange" />
			</p>
		</NcSettingsSection>
		<NcSettingsSection v-if="!settings['taskprocessing.enabled']" :name="t('recognize', 'Classifier process priority')">
			<p v-if="nice === undefined">
				<span class="icon-loading-small" />&nbsp;&nbsp;&nbsp;&nbsp;{{ t('recognize', 'Checking Nice binary') }}
			</p>
			<NcNoteCard v-else-if="nice === false" type="warning">
				{{ t('recognize', 'Could not find the Nice binary. You may need to set the path to a working binary manually.') }}
			</NcNoteCard>
			<p>
				{{ t('recognize', 'Nice binary path') }}
			</p>
			<p>
				<NcTextField v-model="settings['nice_binary']"
					:label-visible="true"
					:label="t('recognize', 'Nice binary path')"
					@update:model-value="onChange" />
			</p>
			<p>&nbsp;</p>
			<p>
				{{ t('recognize', 'Nice value to set the priority of the Node.js processes. The value can only be from 0 to 19 since the Node.js process runs without superuser privileges. The higher the nice value, the lower the priority of the process.') }}
			</p>
			<p>
				<NcTextField v-model="settings['nice_value']"
					type="number"
					:min="0"
					:max="19"
					:step="1"
					:disabled="nice === false"
					@update:model-value="onChange" />
			</p>
		</NcSettingsSection>
		<NcSettingsSection :name="t('recognize', 'Terminal commands') ">
			<p>{{ t('recognize', 'To download all models preliminary to executing the classification jobs, run the following command on the server terminal.') }}</p>
			<pre><code>occ recognize:download-models</code></pre>
			<p>&nbsp;</p>
			<p>{{ t('recognize', 'To trigger a full classification run in the background, run the following command on the server terminal. It does the same as the "Rescan all files" button: it only fills the queues via crawl jobs, the actual classification then happens in background jobs, which can run in parallel.') }}</p>
			<pre><code>occ recognize:recrawl</code></pre>
			<p>&nbsp;</p>
			<p>{{ t('recognize', 'To run a full classification run on the terminal, run the following. It clears the queues and background jobs first, then classifies all files one after another inside your terminal, without using background jobs. Add --retry to skip tagging files that Recognize has already processed (face detection still runs on all images). (This does not work in TaskProcessing mode.)') }}</p>
			<pre><code>occ recognize:classify</code></pre>
			<p>&nbsp;</p>
			<p>{{ t('recognize', 'To stop all pending background processing, run the following. It empties all classifier queues and removes the crawl and classification background jobs, like the "Clear queues and background jobs" button, but keeps face clustering jobs.') }}</p>
			<pre><code>occ recognize:clear-background-jobs</code></pre>
			<p>&nbsp;</p>
			<p>{{ t('recognize', 'To group the detected faces of each user into people right away, run the following. Normally this happens automatically in background jobs. The clustering runs one user after another inside your terminal. Consider adding the parameter --batch-size 10000 for large libraries to avoid PHP memory exhaustion.') }}</p>
			<pre><code>occ recognize:cluster-faces</code></pre>
			<p>&nbsp;</p>
			<p>{{ t('recognize', 'To remove all face clusters but keep the raw detected faces run the following on the terminal:') }}</p>
			<pre><code>occ recognize:reset-face-clusters</code></pre>
			<p>&nbsp;</p>
			<p>{{ t('recognize', 'To remove all detected faces and face clusters run the following on the terminal:') }}</p>
			<pre><code>occ recognize:reset-faces</code></pre>
			<p>&nbsp;</p>
			<p>{{ t('recognize', 'You can reset the tags of all files that have been previously classified by Recognize with the following command:') }}</p>
			<pre><code>occ recognize:reset-tags</code></pre>
			<p>&nbsp;</p>
			<p>{{ t('recognize', 'You can delete all tags that no longer have any files associated with them with the following command:') }}</p>
			<pre><code>occ recognize:cleanup-tags</code></pre>
			<p>&nbsp;</p>
			<p>{{ t('recognize', 'To find and remove face detections that describe the same face of the same user in the same file more than once, run the following. Add --dry-run to only count them without changing anything.') }}</p>
			<pre><code>occ recognize:remove-duplicate-faces --dry-run</code></pre>
			<p>&nbsp;</p>
			<p>{{ t('recognize', 'To remove tags that were created by Recognize version 2 from all files run the following on the terminal:') }}</p>
			<pre><code>occ recognize:remove-legacy-tags</code></pre>
		</NcSettingsSection>
	</div>
</template>

<script>
import { NcNoteCard, NcSettingsSection, NcCheckboxRadioSwitch, NcTextField } from '@nextcloud/vue'
import axios from '@nextcloud/axios'
import { generateOcsUrl, generateUrl } from '@nextcloud/router'
import { loadState } from '@nextcloud/initial-state'
import humanizeDuration from 'humanize-duration'

const TASK_PROCESSING_TASK_TYPES = {
	imagenet: 'recognize:image:classification',
	faces: 'recognize:image:facerecognition',
	movinet: 'recognize:video:classification',
	musicnn: 'recognize:audio:classification',
}

const SETTINGS = ['tensorflow.cores', 'tensorflow.gpu', 'tensorflow.purejs', 'imagenet.enabled', 'landmarks.enabled', 'faces.enabled', 'faces.contactLinking', 'musicnn.enabled', 'movinet.enabled', 'node_binary', 'ffmpeg_binary', 'faces.status', 'imagenet.status', 'landmarks.status', 'movinet.status', 'musicnn.status', 'faces.lastFile', 'imagenet.lastFile', 'landmarks.lastFile', 'movinet.lastFile', 'musicnn.lastFile', 'faces.batchSize', 'imagenet.batchSize', 'landmarks.batchSize', 'movinet.batchSize', 'musicnn.batchSize', 'clusterFaces.status', 'clusterFaces.lastRun', 'nice_binary', 'nice_value', 'concurrency.enabled', 'clusterFaces.concurrency', 'taskprocessing.enabled', 'ignore.excludedFolders']

const BOOLEAN_SETTINGS = ['tensorflow.gpu', 'tensorflow.purejs', 'imagenet.enabled', 'landmarks.enabled', 'faces.enabled', 'faces.contactLinking', 'musicnn.enabled', 'movinet.enabled', 'faces.status', 'imagenet.status', 'landmarks.status', 'movinet.status', 'musicnn.status', 'faces.lastFile', 'imagenet.lastFile', 'landmarks.lastFile', 'movinet.lastFile', 'musicnn.lastFile', 'clusterFaces.status', 'concurrency.enabled', 'taskprocessing.enabled']

// Dimensions of the face embeddings produced by the local model and by the TaskProcessing backend
const LOCAL_FACE_EMBEDDING_DIMENSIONS = 128
const TASK_PROCESSING_FACE_EMBEDDING_DIMENSIONS = 512

const MAX_RELATIVE_DATE = 1000 * 60 * 60 * 24 * 7 // one week

export default {
	name: 'ViewAdmin',
	components: { NcSettingsSection, NcNoteCard, NcCheckboxRadioSwitch, NcTextField },

	data() {
		return {
			loading: false,
			success: false,
			error: '',
			count: -1,
			countQueued: null,
			settings: SETTINGS.reduce((obj, key) => ({ ...obj, [key]: '' }), {}),
			timeout: null,
			avx: undefined,
			platform: undefined,
			musl: undefined,
			nice: undefined,
			nodejs: undefined,
			libtensorflow: undefined,
			wasmtensorflow: undefined,
			gputensorflow: undefined,
			ffmpeg: undefined,
			cron: undefined,
			modelsDownloaded: null,
			modelsDownloadScheduled: false,
			modelsPoll: null,
			imagenetJobs: null,
			facesJobs: null,
			landmarksJobs: null,
			movinetJobs: null,
			musicnnJobs: null,
			clusterFacesJobs: null,
			imagenetTpStats: null,
			facesTpStats: null,
			movinetTpStats: null,
			musicnnTpStats: null,
			tagsEnabled: null,
			recognizeBackendInstalled: false,
			faceEmbeddingDimensions: null,
		}
	},

	computed: {
		faceEmbeddingMismatch() {
			if (!this.faceEmbeddingDimensions) {
				return false
			}
			const expected = this.settings['taskprocessing.enabled']
				? TASK_PROCESSING_FACE_EMBEDDING_DIMENSIONS
				: LOCAL_FACE_EMBEDDING_DIMENSIONS
			return this.faceEmbeddingDimensions !== expected
		},
		readyToClassify() {
			if (this.cron !== 'cron') {
				return false
			}
			if (this.settings['taskprocessing.enabled']) {
				return true
			}
			return Boolean(this.nodejs && (this.libtensorflow || this.wasmtensorflow))
		},
		pureJSReasons() {
			const reasons = []
			if (!this.avx) {
				reasons.push(this.t('recognize', 'Your server does not support AVX instructions'))
			}
			if (this.platform !== 'x86_64') {
				reasons.push(this.t('recognize', 'Your server does not have an x86 64-bit CPU'))
			}
			if (this.musl) {
				reasons.push(this.t('recognize', 'Your server uses musl libc'))
			}
			return reasons
		},
	},

	watch: {
		error(error) {
			if (!error) return
			OC.Notification.showTemporary(error)
		},
	},
	async created() {
		this.modelsDownloaded = loadState('recognize', 'modelsDownloaded')
		this.getModelsStatus()
		this.tagsEnabled = loadState('recognize', 'tagsEnabled')
		this.recognizeBackendInstalled = loadState('recognize', 'recognizeBackendInstalled', false)
		this.faceEmbeddingDimensions = loadState('recognize', 'faceEmbeddingDimensions', null)
		this.getCount()
		this.getAVX()
		this.getPlatform()
		this.getMusl()
		this.getNice()
		this.getNodejsStatus()
		this.getFfmpegStatus()
		this.getLibtensorflowStatus()
		this.getWasmtensorflowStatus()
		this.getGputensorflowStatus()
		this.getCronStatus()
		this.getJobsStatus('imagenet')
		this.getJobsStatus('faces')
		this.getJobsStatus('landmarks')
		this.getJobsStatus('movinet')
		this.getJobsStatus('musicnn')
		this.getJobsStatus('clusterFaces')
		this.getTaskProcessingStats('imagenet')
		this.getTaskProcessingStats('faces')
		this.getTaskProcessingStats('movinet')
		this.getTaskProcessingStats('musicnn')

		setInterval(async () => {
			this.getCount()
			this.loadValue('imagenet.status')
			this.loadValue('faces.status')
			this.loadValue('landmarks.status')
			this.loadValue('movinet.status')
			this.loadValue('musicnn.status')
			this.loadValue('clusterFaces.status')
			this.getJobsStatus('imagenet')
			this.getJobsStatus('faces')
			this.getJobsStatus('landmarks')
			this.getJobsStatus('movinet')
			this.getJobsStatus('musicnn')
			this.getJobsStatus('clusterFaces')
			this.getTaskProcessingStats('imagenet')
			this.getTaskProcessingStats('faces')
			this.getTaskProcessingStats('movinet')
			this.getTaskProcessingStats('musicnn')
		}, 5 * 60 * 1000)

		try {
			const settings = loadState('recognize', 'settings')
			for (const setting of SETTINGS) {
				this.settings[setting] = settings[setting]
				if (BOOLEAN_SETTINGS.includes(setting)) {
					this.settings[setting] = JSON.parse(this.settings[setting])
				}
				if (setting.includes('batchSize') && (this.settings[setting] === '' || settings[setting] === 'null')) {
					this.settings[setting] = 100
				}
				if (setting === 'tensorflow.cores' && this.settings[setting] === '') {
					this.settings[setting] = 0
				}
			}
		} catch (e) {
			this.error = this.t('recognize', 'Failed to load settings')
			throw e
		}
	},

	beforeUnmount() {
		if (this.modelsPoll) {
			clearInterval(this.modelsPoll)
		}
	},

	methods: {
		async onDownloadModels() {
			this.loading = true
			try {
				await axios.get(generateUrl('/apps/recognize/admin/downloadModels'))
				this.modelsDownloadScheduled = true
				this.startModelsPolling()
			} catch (e) {
				this.error = this.t('recognize', 'Failed to schedule the model download')
			} finally {
				this.loading = false
			}
		},
		async getModelsStatus() {
			try {
				const resp = await axios.get(generateUrl('/apps/recognize/admin/modelsStatus'))
				this.modelsDownloaded = resp.data.downloaded
				this.modelsDownloadScheduled = resp.data.scheduled
				if (!this.modelsDownloaded && this.modelsDownloadScheduled) {
					this.startModelsPolling()
				}
			} catch (e) {
				console.error(e)
			}
		},
		startModelsPolling() {
			if (this.modelsPoll) {
				return
			}
			this.modelsPoll = setInterval(async () => {
				await this.getModelsStatus()
				if (this.modelsDownloaded || !this.modelsDownloadScheduled) {
					clearInterval(this.modelsPoll)
					this.modelsPoll = null
				}
			}, 10 * 1000)
		},
		async onReset() {
			this.loading = true
			await axios.get(generateUrl('/apps/recognize/admin/reset'))
			await this.getCount()
			this.loading = false
			this.success = true
			setTimeout(() => {
				this.success = false
			}, 3000)
		},
		async onClearJobs() {
			this.loading = true
			await axios.get(generateUrl('/apps/recognize/admin/clearJobs'))
			await this.getCount()
			this.loading = false
			this.success = true
			setTimeout(() => {
				this.success = false
			}, 3000)
		},
		async onResetFaces() {
			this.loading = true
			await axios.get(generateUrl('/apps/recognize/admin/resetFaces'))
			this.faceEmbeddingDimensions = null
			this.loading = false
			this.success = true
			setTimeout(() => {
				this.success = false
			}, 3000)
		},
		async onRescan() {
			this.loading = true
			await axios.get(generateUrl('/apps/recognize/admin/recrawl'))
			this.loading = false
			this.success = true
			setTimeout(() => {
				this.success = false
			}, 3000)
		},
		async getCount() {
			const resp = await axios.get(generateUrl('/apps/recognize/admin/countQueued'))
			this.countQueued = resp.data
		},
		async getAVX() {
			const resp = await axios.get(generateUrl('/apps/recognize/admin/avx'))
			const { avx } = resp.data
			this.avx = avx
		},
		async getPlatform() {
			const resp = await axios.get(generateUrl('/apps/recognize/admin/platform'))
			const { platform } = resp.data
			this.platform = platform
		},
		async getNice() {
			const resp = await axios.get(generateUrl('/apps/recognize/admin/nice'))
			const { nice } = resp.data
			this.nice = nice
		},
		async getMusl() {
			const resp = await axios.get(generateUrl('/apps/recognize/admin/musl'))
			const { musl } = resp.data
			this.musl = musl
		},
		async getNodejsStatus() {
			try {
				const resp = await axios.get(generateUrl('/apps/recognize/admin/nodejs'))
				const { nodejs } = resp.data
				// Anything but a version string means we could not determine the version
				this.nodejs = typeof nodejs === 'string' && nodejs !== '' ? nodejs : false
			} catch (e) {
				console.error(e)
				this.nodejs = false
			}
		},
		async getFfmpegStatus() {
			try {
				const resp = await axios.get(generateUrl('/apps/recognize/admin/ffmpeg'))
				const { ffmpeg } = resp.data
				// Anything but a version string means we could not determine the version
				this.ffmpeg = typeof ffmpeg === 'string' && ffmpeg !== '' ? ffmpeg : false
			} catch (e) {
				console.error(e)
				this.ffmpeg = false
			}
		},
		async getLibtensorflowStatus() {
			const resp = await axios.get(generateUrl('/apps/recognize/admin/libtensorflow'))
			const { libtensorflow } = resp.data
			this.libtensorflow = libtensorflow
		},
		async getWasmtensorflowStatus() {
			const resp = await axios.get(generateUrl('/apps/recognize/admin/wasmtensorflow'))
			const { wasmtensorflow } = resp.data
			this.wasmtensorflow = wasmtensorflow
		},
		async getGputensorflowStatus() {
			const resp = await axios.get(generateUrl('/apps/recognize/admin/gputensorflow'))
			const { gputensorflow } = resp.data
			this.gputensorflow = gputensorflow
		},
		async getCronStatus() {
			const resp = await axios.get(generateUrl('/apps/recognize/admin/cron'))
			const { cron } = resp.data
			this.cron = cron
		},
		async getJobsStatus(task) {
			const resp = await axios.get(generateUrl(`/apps/recognize/admin/jobs/${task}`))
			const { scheduled, lastRun } = resp.data
			this[task + 'Jobs'] = { scheduled, lastRun }
		},
		async getTaskProcessingStats(classifier) {
			const taskTypeId = TASK_PROCESSING_TASK_TYPES[classifier]
			if (!taskTypeId) {
				return
			}
			try {
				const url = generateOcsUrl('/taskprocessing/queue_stats')
					+ '?taskTypeIds[]=' + encodeURIComponent(taskTypeId)
				const resp = await axios.get(url, {
					headers: { 'OCS-APIRequest': 'true', Accept: 'application/json' },
				})
				const data = resp.data?.ocs?.data ?? {}
				this[classifier + 'TpStats'] = {
					scheduled: data.scheduled_count ?? 0,
					running: data.running_count ?? 0,
				}
			} catch (e) {
				this[classifier + 'TpStats'] = null
			}
		},
		onChange() {
			if (this.timeout) {
				clearTimeout(this.timeout)
			}
			setTimeout(() => {
				this.submit()
			}, 1000)
		},

		async submit() {
			this.loading = true
			for (const setting in this.settings) {
				if (setting.includes('status') || setting.includes('lastFile')) {
					continue
				}
				await this.setValue(setting, this.settings[setting])
			}
			this.loading = false
			this.success = true
			setTimeout(() => {
				this.success = false
			}, 3000)
		},

		async loadValue(setting) {
			this.settings[setting] = await this.getValue(setting)
			if (BOOLEAN_SETTINGS.includes(setting)) {
				this.settings[setting] = JSON.parse(this.settings[setting])
			}
		},
		async setValue(setting, value) {
			try {
				if (BOOLEAN_SETTINGS.includes(setting)) {
					value = JSON.stringify(value)
				}
				await axios.put(generateUrl(`/apps/recognize/admin/settings/${setting}`), {
					value,
				})
			} catch (e) {
				this.error = this.t('recognize', 'Failed to save settings')
				throw e
			}
		},

		async getValue(setting) {
			try {
				const res = await axios.get(generateUrl(`/apps/recognize/admin/settings/${setting}`))
				if (res.status !== 200) {
					this.error = this.t('recognize', 'Failed to load settings')
					console.error('Failed request', res)
					return
				}
				return res.data.value
			} catch (e) {
				this.error = this.t('recognize', 'Failed to load settings')
				throw e
			}
		},

		showDate(timestamp) {
			if (!timestamp) {
				return this.t('recognize', 'never')
			}
			const date = new Date(Number(timestamp) * 1000)
			const age = Date.now() - date
			if (age < MAX_RELATIVE_DATE) {
				const duration = humanizeDuration(age, {
					language: OC.getLanguage().split('-')[0],
					units: ['d', 'h', 'm', 's'],
					largest: 1,
					round: true,
				})
				return this.t('recognize', '{time} ago', { time: duration })
			} else {
				return date.toLocaleDateString()
			}
		},
	},
}
</script>
<style>
figure[class^='icon-'] {
	display: inline-block;
}

#recognize {
	position: relative;
}

#recognize .loading,
#recognize .success {
	position: fixed;
	top: 70px;
	right: 20px;
}

#recognize .recognize-steps {
	list-style: decimal;
	padding-inline-start: 20px;
}

#recognize .recognize-steps li {
	margin-bottom: 8px;
}

#recognize h3 {
	margin-top: 20px;
	font-weight: bold;
}

#recognize a:link, #recognize a:visited, #recognize a:hover {
	text-decoration: underline;
}
</style>
