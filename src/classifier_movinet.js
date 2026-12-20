const path = require('path')
const fsSync = require('fs')
const _ = require('lodash')
const execa = require('execa')

let tf, getPort, StaticServer
let PUREJS = false
if (process.env.RECOGNIZE_PUREJS === 'true') {
	tf = require('@tensorflow/tfjs')
	getPort = require('get-port')
	StaticServer = require('static-server')
	PUREJS = true
} else {
	try {
		if (process.env.RECOGNIZE_GPU === 'true') {
			tf = require('@tensorflow/tfjs-node-gpu')
		} else {
			tf = require('@tensorflow/tfjs-node')
		}
	} catch (e) {
		console.error(e)
		console.error('Trying js-only mode')
		tf = require('@tensorflow/tfjs')
		PUREJS = true
	}
}

const Movinet = require('./movinet/MovinetModel.js')
const { downloadAll } = require('./model-manager.js')

if (process.argv.length < 3) throw new Error('Incorrect arguments: node classify.js ...<IMAGE_FILES> | node classify.js -')

/**
 * Movinet's conv3d ops can crash on GPU builds lacking the platform
 * ("could not find registered platform"); rerun the file in a cpu-only
 * subprocess so it still gets tagged instead of producing no labels.
 */
async function inferLabels(model, path) {
	try {
		const results = await model.inference(path, { topK: 6 })
		return results
			.filter(result => {
				console.error(result)
				return result.probability >= 0.85
			})
			.map(result => result.className)
	} catch (e) {
		if (PUREJS || process.env.RECOGNIZE_GPU !== 'true') {
			throw e
		}
		console.error('Movinet inference failed, retrying without GPU')
		console.error(e)
		const { stdout } = await execa(process.execPath, [__filename, path], {
			env: { ...process.env, RECOGNIZE_GPU: 'false' },
		})
		return JSON.parse(stdout)
	}
}

/**
 *
 */
async function main() {
	const modelPath = path.resolve(__dirname, '..', 'models', 'movinet-a3')

	const modelFileName = 'model.json'
	let modelUrl
	if (PUREJS) {
		// See https://github.com/tensorflow/tfjs/issues/4927
		const port = await getPort()
		const server = new StaticServer({
			rootPath: modelPath,
			port,
		})

		await new Promise(resolve => server.start(resolve))

		modelUrl = `http://localhost:${port}/${modelFileName}`
	} else {
		modelUrl = `${modelPath}/`
	}

	// Download models on first run
	if (!fsSync.existsSync(modelPath)) {
		await downloadAll()
	}

	const model = await Movinet.create(modelUrl)
	const getStdin = (await import('get-stdin')).default

	const paths = process.argv[2] === '-'
		? (await getStdin()).split('\n')
		: process.argv.slice(2)

	for (const path of paths) {
		try {
			const labels = await inferLabels(model, path)
			console.log(JSON.stringify(_.uniq(labels)))
		} catch (e) {
			console.error(e)
			console.log('[]')
		}
	}
}

tf.setBackend(process.env.RECOGNIZE_PUREJS === 'true' ? 'cpu' : 'tensorflow')
	.then(() => main())
	.then(() => process.exit(0))
	.catch(e => {
		console.error(e)
		process.exit(1)
	})
