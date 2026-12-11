/* eslint-disable import/prefer-default-export */
/* eslint-disable import/no-extraneous-dependencies */
import { initializeApp } from 'firebase/app';
import {
	getAuth,
	connectAuthEmulator,
	signInWithEmailAndPassword,
	onAuthStateChanged,
	signOut,
	signInAnonymously,
	sendSignInLinkToEmail,
	isSignInWithEmailLink,
	signInWithEmailLink,
	signInWithRedirect,
	getRedirectResult,
	linkWithCredential,
	EmailAuthProvider,
	GoogleAuthProvider,
	OAuthProvider,
	GithubAuthProvider,
	fetchSignInMethodsForEmail,
} from 'firebase/auth';
import {
	getDatabase,
	connectDatabaseEmulator,
	ref,
	push,
	set,
	update,
	remove,
	get,
	child,
	query,
	orderByChild,
	orderByKey,
	orderByValue,
	limitToFirst,
	limitToLast,
	startAt,
	endAt,
	equalTo,
	onValue,
	off,
	serverTimestamp,
	onChildAdded,
	onChildRemoved,
} from 'firebase/database';
import {
	getMessaging,
	onRegistered,
	onMessage,
	register,
} from 'firebase/messaging';

/**
 * Read Firebase client config from the WP script-module data element.
 * Returns {} when the element is missing or JSON is invalid (common on
 * alpha/staging when Firebase constants are not defined).
 *
 * @return {Object} Firebase config object.
 */
function loadFirebaseConfig() {
	const el = document.getElementById('wp-script-module-data-@prc/firebase');
	if (!el?.textContent) {
		return {};
	}
	try {
		return JSON.parse(el.textContent);
	} catch (err) {
		// eslint-disable-next-line no-console -- note error loading FB
		console.error('loadFirebaseConfig error:', err);
		return {};
	}
}

/**
 * Whether config has a usable apiKey so initializeApp / getAuth won't throw
 * auth/invalid-api-key.
 *
 * @param {Object} config Firebase config from script-module data.
 * @return {boolean} True when apiKey is a non-empty string.
 */
function isUsableFirebaseConfig(config) {
	return (
		config && typeof config.apiKey === 'string' && config.apiKey.length > 0
	);
}

const firebaseConfig = loadFirebaseConfig();
let _app = null;
let _auth = null;

// Set by PHP only on a local environment that opts in (`Emulator::filter_client_config()`).
const { emulator } = firebaseConfig;

if (isUsableFirebaseConfig(firebaseConfig)) {
	_app = initializeApp(firebaseConfig);
	_auth = getAuth(_app);
	if (emulator) {
		connectAuthEmulator(
			_auth,
			`http://${emulator.host}:${emulator.authPort}`
		);
	}
}

const emulatedDatabases = new WeakSet();

/**
 * Route a Database instance to the emulator before its first use.
 * The SDK throws when an instance that already started is connected again.
 *
 * @param {import('firebase/database').Database} db Realtime Database.
 * @return {import('firebase/database').Database} The same instance.
 */
function withEmulator(db) {
	if (!emulatedDatabases.has(db)) {
		connectDatabaseEmulator(db, emulator.host, emulator.databasePort);
		emulatedDatabases.add(db);
	}
	return db;
}

/**
 * Logical Realtime Database names. Keep in sync with the PHP
 * `PRC\Platform\Firebase\Database_Registry` constants.
 */
const _DATABASES = Object.freeze({
	INTERACTIVE_FEATURES: 'interactive-features',
	QUIZ_BUILDER: 'quiz-builder',
	DATASETS: 'datasets',
	USER_ACCOUNTS: 'user-accounts',
	USER_SURVEYS: 'user-surveys',
	DATA_TABLE_BUILDER: 'data-table-builder',
	EMAIL_BUILDER: 'email-builder',
});

const KNOWN_DATABASE_NAMES = new Set(Object.values(_DATABASES));

/**
 * @typedef {Object} DatabaseTarget
 * @property {import('firebase/database').Database} db     Realtime Database.
 * @property {string}                               prefix Path prefix: `{blogId}/` or `''`.
 * @property {(relative: string) => string}         path   Prefixes a path relative to the name's data root.
 */

/**
 * Return the Realtime Database and path prefix for a logical name.
 *
 * Targets come from the `databaseTargets` map in the script-module data,
 * which lists only names whose URL is set. A name without an entry gets the
 * app's default database (the `databaseURL` config value) and prefix `''`,
 * so callers keep the old database and paths until the cutover.
 *
 * @param {string} name One of the `DATABASES` values.
 * @return {DatabaseTarget|null} Target, or null when the app did not initialize.
 * @throws {Error} When `name` is not a `DATABASES` value.
 */
function _getDatabaseTarget(name) {
	if (!KNOWN_DATABASE_NAMES.has(name)) {
		throw new Error(`Unknown Firebase database name: ${name}`);
	}
	if (!_app) {
		return null;
	}
	const target = firebaseConfig.databaseTargets?.[name];
	const isConfigured =
		typeof target?.url === 'string' && target.url.length > 0;
	const db = isConfigured ? getDatabase(_app, target.url) : getDatabase(_app);
	if (emulator) {
		withEmulator(db);
	}
	const prefix =
		isConfigured && typeof target.prefix === 'string' ? target.prefix : '';
	return Object.freeze({
		db,
		prefix,
		path: (relative) => `${prefix}${relative}`,
	});
}

/**
 * Whether the cutover write freeze is on. Server routes that write Firebase
 * return 503 while it is, so UI that writes can hide itself.
 *
 * @return {boolean} True while `wp prc firebase freeze` is on.
 */
function _isWritesFrozen() {
	return firebaseConfig.writesFrozen === true;
}

const _signInWithEmailAndPassword = signInWithEmailAndPassword;
const _onAuthStateChanged = onAuthStateChanged;
const _signOut = signOut;
const _signInAnonymously = signInAnonymously;
const _sendSignInLinkToEmail = sendSignInLinkToEmail;
const _isSignInWithEmailLink = isSignInWithEmailLink;
const _signInWithEmailLink = signInWithEmailLink;
const _signInWithRedirect = signInWithRedirect;
const _getRedirectResult = getRedirectResult;
const _linkWithCredential = linkWithCredential;
const _EmailAuthProvider = EmailAuthProvider;
const _GoogleAuthProvider = GoogleAuthProvider;
const _OAuthProvider = OAuthProvider;
const _GithubAuthProvider = GithubAuthProvider;
const _fetchSignInMethodsForEmail = fetchSignInMethodsForEmail;
const _db = emulator
	? (...args) => withEmulator(getDatabase(...args))
	: getDatabase;
const _ref = ref;
const _push = push;
const _set = set;
const _update = update;
const _remove = remove;
const _get = get;
const _child = child;
const _query = query;
const _orderByChild = orderByChild;
const _orderByKey = orderByKey;
const _orderByValue = orderByValue;
const _limitToFirst = limitToFirst;
const _limitToLast = limitToLast;
const _startAt = startAt;
const _endAt = endAt;
const _equalTo = equalTo;
const _onValue = onValue;
const _off = off;
const _serverTimestamp = serverTimestamp;
const _onChildAdded = onChildAdded;
const _onChildRemoved = onChildRemoved;
const _getMessaging = getMessaging;
const _onRegistered = onRegistered;
const _onMessage = onMessage;
const _register = register;
const _messagingSwUrl =
	typeof firebaseConfig?.swConfig?.messagingSwUrl === 'string'
		? firebaseConfig.swConfig.messagingSwUrl
		: '';
const _vapidKey =
	typeof firebaseConfig?.swConfig?.vapidKey === 'string'
		? firebaseConfig.swConfig.vapidKey
		: '';
export {
	_app as app,
	_auth as auth,
	_signInWithEmailAndPassword as signInWithEmailAndPassword,
	_onAuthStateChanged as onAuthStateChanged,
	_signOut as signOut,
	_signInAnonymously as signInAnonymously,
	_sendSignInLinkToEmail as sendSignInLinkToEmail,
	_isSignInWithEmailLink as isSignInWithEmailLink,
	_signInWithEmailLink as signInWithEmailLink,
	_signInWithRedirect as signInWithRedirect,
	_getRedirectResult as getRedirectResult,
	_linkWithCredential as linkWithCredential,
	_EmailAuthProvider as EmailAuthProvider,
	_GoogleAuthProvider as GoogleAuthProvider,
	_OAuthProvider as OAuthProvider,
	_GithubAuthProvider as GithubAuthProvider,
	_fetchSignInMethodsForEmail as fetchSignInMethodsForEmail,
	_db as getDatabase,
	_DATABASES as DATABASES,
	_getDatabaseTarget as getDatabaseTarget,
	_isWritesFrozen as isWritesFrozen,
	_ref as ref,
	_push as push,
	_set as set,
	_update as update,
	_remove as remove,
	_get as get,
	_child as child,
	_query as query,
	_orderByChild as orderByChild,
	_orderByKey as orderByKey,
	_orderByValue as orderByValue,
	_limitToFirst as limitToFirst,
	_limitToLast as limitToLast,
	_startAt as startAt,
	_endAt as endAt,
	_equalTo as equalTo,
	_onValue as onValue,
	_off as off,
	_serverTimestamp as serverTimestamp,
	_onChildAdded as onChildAdded,
	_onChildRemoved as onChildRemoved,
	_getMessaging as getMessaging,
	_onRegistered as onRegistered,
	_onMessage as onMessage,
	_register as register,
	_messagingSwUrl as messagingSwUrl,
	_vapidKey as vapidKey,
};
