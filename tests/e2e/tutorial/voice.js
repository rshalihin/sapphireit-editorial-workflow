/**
 * Narration for the tutorial videos: a spoken copy of every caption, laid
 * under the chapter's video once it is saved.
 *
 * Each caption is read by a neural text-to-speech voice (edge-tts, Microsoft's
 * online voices) and cached by voice and text in docs/tutorial/video/voice/,
 * so a re-run only synthesizes captions that changed. `caption()` holds each
 * caption until its clip has finished, and notes when it appeared;
 * `saveChapterVideo()` then mixes the clips in at those moments and writes
 * `<chapter>.mp4` next to the silent `<chapter>.webm`.
 *
 * Off unless CWM_TUTORIAL_VOICE names a voice, which the runner sets
 * (`--voice=off` turns it off). Needs Python with `edge-tts`, and ffmpeg on
 * PATH, in FFMPEG_PATH, or from the `imageio-ffmpeg` Python package:
 *
 *     python -m pip install --user edge-tts imageio-ffmpeg
 *
 * CommonJS, so bin/record-tutorial.js can use it before Playwright starts.
 */
const crypto = require( 'crypto' );
const fs = require( 'fs' );
const path = require( 'path' );
const { spawnSync } = require( 'child_process' );

/**
 * Environment variable that names the voice, or `off`.
 *
 * @type {string}
 */
const VOICE_ENV = 'CWM_TUTORIAL_VOICE';

/**
 * The voice the runner uses unless told otherwise.
 *
 * @type {string}
 */
const DEFAULT_VOICE = 'en-US-AndrewNeural';

/**
 * Silence after a clip before the next action, so speech never runs into it.
 *
 * @type {number}
 */
const TAIL_MS = 600;

/**
 * Tries per clip before giving up on the speech service.
 *
 * @type {number}
 */
const RETRIES = 6;

const VIDEO_DIR = path.join( __dirname, '../../../docs/tutorial/video' );
const CACHE_DIR = path.join( VIDEO_DIR, 'voice' );
const PYTHON = process.env.PYTHON || 'python';

/**
 * Captions shown in the current chapter: clip file and milliseconds since
 * the chapter's page opened.
 *
 * @type {{file: string, at: number}[]}
 */
let cues = [];

/**
 * When the current chapter's page opened, as Date.now().
 *
 * @type {number}
 */
let chapterStart = Date.now();

let ffmpeg;

/**
 * The voice in use, or null when narration is off.
 *
 * @return {string|null} Voice name.
 */
function voice() {
	const value = process.env[ VOICE_ENV ];

	return value && 'off' !== value ? value : null;
}

/**
 * Finds ffmpeg: FFMPEG_PATH, then PATH, then the imageio-ffmpeg package.
 *
 * @return {string} Executable path.
 */
function ffmpegPath() {
	if ( ffmpeg ) {
		return ffmpeg;
	}

	const candidates = [ process.env.FFMPEG_PATH, 'ffmpeg' ].filter( Boolean );

	for ( const candidate of candidates ) {
		if ( 0 === spawnSync( candidate, [ '-version' ] ).status ) {
			ffmpeg = candidate;
			return ffmpeg;
		}
	}

	const found = spawnSync( PYTHON, [
		'-c',
		'import imageio_ffmpeg; print(imageio_ffmpeg.get_ffmpeg_exe())',
	] );

	if ( 0 === found.status ) {
		ffmpeg = found.stdout.toString().trim();
		return ffmpeg;
	}

	throw new Error(
		'Narration needs ffmpeg: put it on PATH, set FFMPEG_PATH, or run ' +
			'"python -m pip install --user imageio-ffmpeg". Or pass --voice=off.'
	);
}

/**
 * Length of an audio file, read from ffmpeg's header dump.
 *
 * @param {string} file Audio file.
 * @return {number} Milliseconds.
 */
function durationMs( file ) {
	const probe = spawnSync( ffmpegPath(), [ '-hide_banner', '-i', file ] );
	const match = /Duration: (\d+):(\d+):(\d+(?:\.\d+)?)/.exec(
		probe.stderr.toString()
	);

	if ( ! match ) {
		throw new Error( `Could not read the length of ${ file }` );
	}

	return Math.round(
		( Number( match[ 1 ] ) * 3600 +
			Number( match[ 2 ] ) * 60 +
			Number( match[ 3 ] ) ) *
			1000
	);
}

/**
 * The spoken clip for a caption, synthesized on first use.
 *
 * @param {string} text Caption text.
 * @return {{file: string, ms: number}|null} Clip, or null when narration is off.
 */
function clipFor( text ) {
	const name = voice();

	if ( ! name ) {
		return null;
	}

	const hash = crypto
		.createHash( 'sha1' )
		.update( `${ name }\n${ text }` )
		.digest( 'hex' )
		.slice( 0, 16 );
	const file = path.join( CACHE_DIR, `${ hash }.mp3` );
	const meta = path.join( CACHE_DIR, `${ hash }.json` );

	if ( fs.existsSync( meta ) && fs.existsSync( file ) ) {
		return { file, ms: JSON.parse( fs.readFileSync( meta, 'utf8' ) ).ms };
	}

	fs.mkdirSync( CACHE_DIR, { recursive: true } );

	// The service now and then answers with no audio; a retry usually works.
	let tts;

	for ( let attempt = 1; attempt <= RETRIES; attempt++ ) {
		tts = spawnSync( PYTHON, [
			'-m',
			'edge_tts',
			'--voice',
			name,
			'--text',
			text,
			'--write-media',
			file,
		] );

		if ( 0 === tts.status && fs.existsSync( file ) ) {
			break;
		}

		fs.rmSync( file, { force: true } );
		Atomics.wait(
			new Int32Array( new SharedArrayBuffer( 4 ) ),
			0,
			0,
			3000 * attempt
		);
	}

	if ( 0 !== tts.status || ! fs.existsSync( file ) ) {
		throw new Error(
			'Narration failed. It needs Python with edge-tts ' +
				'("python -m pip install --user edge-tts") and a connection to ' +
				`Microsoft's speech service. Or pass --voice=off.
Caption: ${ text }
${ tts.stderr }`
		);
	}

	const ms = durationMs( file );

	fs.writeFileSync( meta, JSON.stringify( { voice: name, text, ms } ) );

	return { file, ms };
}

/**
 * Synthesizes every sentence-like string in a spec up front, so recording
 * never pauses on the speech service. Captions built at run time are
 * synthesized when shown.
 *
 * @param {string} specFile Spec path.
 * @return {number} Number of strings voiced.
 */
function prepare( specFile ) {
	if ( ! voice() ) {
		return 0;
	}

	ffmpegPath();

	const source = fs.readFileSync( specFile, 'utf8' );
	const strings = new Set();

	for ( const match of source.matchAll( /'((?:\\.|[^'\\\n])*)'/g ) ) {
		const text = match[ 1 ].replace( /\\(.)/g, '$1' );

		if ( text.split( /\s+/ ).length >= 4 ) {
			strings.add( text );
		}
	}

	for ( const text of strings ) {
		clipFor( text );
	}

	return strings.size;
}

/**
 * Starts the cue list for a chapter. Call when the chapter's page opens.
 */
function startChapter() {
	cues = [];
	chapterStart = Date.now();
}

/**
 * Notes a caption as shown now, and returns how long to hold it so its clip
 * plays to the end.
 *
 * @param {string} text Caption text.
 * @return {number} Milliseconds the narration needs; 0 when off.
 */
function speak( text ) {
	const clip = clipFor( text );

	if ( ! clip ) {
		return 0;
	}

	cues.push( { file: clip.file, at: Date.now() - chapterStart } );

	return clip.ms + TAIL_MS;
}

/**
 * Mixes the chapter's clips under its saved video as `<slug>.mp4`.
 *
 * The cue times are measured from when the page opened, the video's from its
 * first frame. Both end when the page closes, so the difference in length is
 * the offset between them.
 *
 * @param {string} webm     Saved video.
 * @param {number} closedAt Date.now() when the page closed.
 */
function narrate( webm, closedAt ) {
	if ( ! voice() || ! cues.length ) {
		return;
	}

	const offset = durationMs( webm ) - ( closedAt - chapterStart );
	const inputs = [ '-i', webm ];
	const filters = [];
	const labels = [];

	cues.forEach( ( cue, index ) => {
		const delay = Math.max( 0, Math.round( cue.at + offset ) );

		inputs.push( '-i', cue.file );
		filters.push(
			`[${ index + 1 }:a]adelay=${ delay }:all=1[a${ index }]`
		);
		labels.push( `[a${ index }]` );
	} );

	filters.push(
		`${ labels.join( '' ) }amix=inputs=${
			labels.length
		}:duration=longest:normalize=0[voice]`
	);

	const out = webm.replace( /\.webm$/, '.mp4' );
	const result = spawnSync( ffmpegPath(), [
		'-y',
		'-hide_banner',
		'-loglevel',
		'error',
		...inputs,
		'-filter_complex',
		filters.join( ';' ),
		'-map',
		'0:v',
		'-map',
		'[voice]',
		'-c:v',
		'libx264',
		'-preset',
		'medium',
		'-crf',
		'20',
		'-pix_fmt',
		'yuv420p',
		'-c:a',
		'aac',
		'-b:a',
		'160k',
		'-movflags',
		'+faststart',
		out,
	] );

	if ( 0 !== result.status ) {
		throw new Error( `Could not narrate ${ webm }:\n${ result.stderr }` );
	}
}

module.exports = {
	DEFAULT_VOICE,
	VOICE_ENV,
	narrate,
	prepare,
	speak,
	startChapter,
};
