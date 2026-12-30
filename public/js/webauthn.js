/**
 * Shared browser WebAuthn helpers for registration, login assertions, and
 * re-authentication. Importing this module has no side effects.
 */

export const WebAuthnErrorCode = Object.freeze({
    UNSUPPORTED: 'unsupported',
    CANCELLED: 'cancelled',
    FAILED: 'failed',
});

const ERROR_MESSAGES = Object.freeze({
    [WebAuthnErrorCode.UNSUPPORTED]: 'WebAuthn is not supported in this browser.',
    [WebAuthnErrorCode.CANCELLED]: 'The security key request was cancelled.',
    [WebAuthnErrorCode.FAILED]: 'The security key request failed.',
});

export class WebAuthnError extends Error {
    /**
     * @param {string} code One of WebAuthnErrorCode.
     * @param {string} message User-safe description.
     * @param {{cause?: *}} [options]
     */
    constructor(code, message, {cause = null} = {}) {
        super(message);
        this.name = 'WebAuthnError';
        this.code = code;
        if (cause !== null) {
            this.cause = cause;
        }
    }
}

function unsupportedError() {
    return new WebAuthnError(WebAuthnErrorCode.UNSUPPORTED, ERROR_MESSAGES[WebAuthnErrorCode.UNSUPPORTED]);
}

function cancelledError() {
    return new WebAuthnError(WebAuthnErrorCode.CANCELLED, ERROR_MESSAGES[WebAuthnErrorCode.CANCELLED]);
}

/**
 * Classify a WebAuthn failure without leaking raw DOMExceptions to callers.
 * User cancellation/timeout (NotAllowedError), an AbortSignal abort, and
 * missing/unsupported APIs are distinguished from other failures.
 *
 * @param {*} error
 * @returns {WebAuthnError}
 */
export function mapWebAuthnError(error) {
    if (error instanceof WebAuthnError) {
        return error;
    }
    const name = error !== null && typeof error === 'object' ? error.name : '';
    if (name === 'NotAllowedError' || name === 'AbortError') {
        return new WebAuthnError(
            WebAuthnErrorCode.CANCELLED,
            ERROR_MESSAGES[WebAuthnErrorCode.CANCELLED],
            {cause: error},
        );
    }
    if (name === 'NotSupportedError') {
        return new WebAuthnError(
            WebAuthnErrorCode.UNSUPPORTED,
            ERROR_MESSAGES[WebAuthnErrorCode.UNSUPPORTED],
            {cause: error},
        );
    }
    return new WebAuthnError(
        WebAuthnErrorCode.FAILED,
        ERROR_MESSAGES[WebAuthnErrorCode.FAILED],
        {cause: error},
    );
}

function safeProperty(object, key) {
    if (object === null || object === undefined) {
        return undefined;
    }
    try {
        return object[key];
    } catch {
        return undefined;
    }
}

function hasPublicKeyCredential(environment) {
    const publicKeyCredential = safeProperty(environment, 'PublicKeyCredential');
    return typeof publicKeyCredential === 'function'
        || (typeof publicKeyCredential === 'object' && publicKeyCredential !== null);
}

function readNavigatorCredentials(environment) {
    return safeProperty(safeProperty(environment, 'navigator'), 'credentials');
}

/**
 * Inspect WebAuthn feature availability for an environment (defaults to the
 * current browser) without touching navigator.credentials.
 *
 * @param {*} [environment]
 * @returns {{
 *   supported: boolean,
 *   status: 'supported'|'unsupported',
 *   hasPublicKeyCredential: boolean,
 *   hasCreate: boolean,
 *   hasGet: boolean,
 * }}
 */
export function getWebAuthnSupport(environment = globalThis) {
    const credentials = readNavigatorCredentials(environment);
    const availablePublicKeyCredential = hasPublicKeyCredential(environment);
    const hasCreate = typeof safeProperty(credentials, 'create') === 'function';
    const hasGet = typeof safeProperty(credentials, 'get') === 'function';
    const supported = availablePublicKeyCredential && hasCreate && hasGet;
    return Object.freeze({
        supported,
        status: supported ? 'supported' : 'unsupported',
        hasPublicKeyCredential: availablePublicKeyCredential,
        hasCreate,
        hasGet,
    });
}

/** True when PublicKeyCredential and navigator.credentials.create/get exist. */
export function isWebAuthnSupported(environment = globalThis) {
    return getWebAuthnSupport(environment).supported;
}

/**
 * Build a credentials provider around an environment's navigator.credentials.
 * The provider is resolved lazily on each call so feature detection and test
 * overrides take effect without import-time access.
 *
 * @param {*} [environment]
 * @returns {{create: (options: *) => Promise<*>, get: (options: *) => Promise<*>}}
 */
export function createCredentialProvider(environment = globalThis) {
    return Object.freeze({
        async create(options) {
            const credentials = readNavigatorCredentials(environment);
            if (!hasPublicKeyCredential(environment)
                || typeof safeProperty(credentials, 'create') !== 'function') {
                throw unsupportedError();
            }
            return credentials.create(options);
        },
        async get(options) {
            const credentials = readNavigatorCredentials(environment);
            if (!hasPublicKeyCredential(environment)
                || typeof safeProperty(credentials, 'get') !== 'function') {
                throw unsupportedError();
            }
            return credentials.get(options);
        },
    });
}

/** Default provider backed by the browser's navigator.credentials. */
export const defaultCredentialProvider = createCredentialProvider();

const BASE64URL_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';

function base64UrlValue(code) {
    if (code >= 65 && code <= 90) {
        return code - 65;
    }
    if (code >= 97 && code <= 122) {
        return code - 71;
    }
    if (code >= 48 && code <= 57) {
        return code + 4;
    }
    if (code === 45) {
        return 62;
    }
    if (code === 95) {
        return 63;
    }
    return -1;
}

/**
 * Decode a strict unpadded base64url string to a Uint8Array. Rejects padding,
 * non-URL-safe characters, invalid lengths, and non-zero trailing bits.
 *
 * @param {string} value
 * @returns {Uint8Array}
 */
export function base64UrlToBytes(value) {
    if (typeof value !== 'string') {
        throw new TypeError('Base64url input must be a string.');
    }
    if (value.length === 0) {
        return new Uint8Array(0);
    }
    if (value.length % 4 === 1) {
        throw new RangeError('Invalid base64url length.');
    }
    const output = new Uint8Array(Math.floor((value.length * 3) / 4));
    let buffer = 0;
    let bits = 0;
    let index = 0;
    for (let i = 0; i < value.length; i++) {
        const decoded = base64UrlValue(value.charCodeAt(i));
        if (decoded < 0) {
            throw new RangeError('Invalid base64url character.');
        }
        buffer = (buffer << 6) | decoded;
        bits += 6;
        if (bits >= 8) {
            bits -= 8;
            output[index++] = (buffer >> bits) & 0xff;
            buffer &= (1 << bits) - 1;
        }
    }
    if (buffer !== 0) {
        throw new RangeError('Invalid base64url encoding.');
    }
    return output;
}

function toUint8Array(value) {
    if (value instanceof Uint8Array) {
        return value;
    }
    if (ArrayBuffer.isView(value)) {
        return new Uint8Array(value.buffer, value.byteOffset, value.byteLength);
    }
    if (value instanceof ArrayBuffer) {
        return new Uint8Array(value);
    }
    throw new TypeError('Expected an ArrayBuffer or ArrayBufferView.');
}

/**
 * Encode bytes as an unpadded base64url string.
 *
 * @param {ArrayBuffer|ArrayBufferView} value
 * @returns {string}
 */
export function bytesToBase64Url(value) {
    const bytes = toUint8Array(value);
    let output = '';
    for (let i = 0; i < bytes.length; i += 3) {
        const first = bytes[i];
        const second = i + 1 < bytes.length ? bytes[i + 1] : 0;
        const third = i + 2 < bytes.length ? bytes[i + 2] : 0;
        output += BASE64URL_ALPHABET[first >> 2];
        output += BASE64URL_ALPHABET[((first & 0x03) << 4) | (second >> 4)];
        if (i + 1 < bytes.length) {
            output += BASE64URL_ALPHABET[((second & 0x0f) << 2) | (third >> 6)];
        }
        if (i + 2 < bytes.length) {
            output += BASE64URL_ALPHABET[third & 0x3f];
        }
    }
    return output;
}

/** Decode a strict base64url string to an ArrayBuffer. */
export function base64UrlToArrayBuffer(value) {
    return base64UrlToBytes(value).buffer;
}

/** Encode an ArrayBuffer or ArrayBufferView as base64url. */
export function arrayBufferToBase64Url(value) {
    return bytesToBase64Url(value);
}

function requireObject(value, label) {
    if (value === null || typeof value !== 'object' || Array.isArray(value)) {
        throw new TypeError(`${label} must be an object.`);
    }
    return value;
}

function convertChallenge(value) {
    if (typeof value !== 'string' || value === '') {
        throw new TypeError('WebAuthn challenge must be a non-empty base64url string.');
    }
    return base64UrlToArrayBuffer(value);
}

function convertCredentialDescriptor(descriptor, label) {
    requireObject(descriptor, label);
    if (typeof descriptor.id !== 'string' || descriptor.id === '') {
        throw new TypeError(`${label}.id must be a non-empty base64url string.`);
    }
    const type = descriptor.type ?? 'public-key';
    if (type !== 'public-key') {
        throw new TypeError(`${label}.type must be "public-key".`);
    }
    const converted = {
        ...descriptor,
        id: base64UrlToArrayBuffer(descriptor.id),
        type,
    };
    if (descriptor.transports === undefined || descriptor.transports === null) {
        delete converted.transports;
    } else {
        if (!Array.isArray(descriptor.transports)
            || descriptor.transports.some((transport) => typeof transport !== 'string')) {
            throw new TypeError(`${label}.transports must be an array of strings.`);
        }
        converted.transports = [...descriptor.transports];
    }
    return converted;
}

function convertCredentialDescriptors(descriptors, label) {
    if (descriptors === undefined || descriptors === null) {
        return null;
    }
    if (!Array.isArray(descriptors)) {
        throw new TypeError(`${label} must be an array.`);
    }
    return descriptors.map((descriptor, index) => convertCredentialDescriptor(descriptor, `${label}[${index}]`));
}

/**
 * Convert server registration options (JSON base64url strings) to
 * PublicKeyCredentialCreationOptions for navigator.credentials.create().
 *
 * @param {*} serverOptions
 * @returns {object}
 */
export function convertRegistrationOptions(serverOptions) {
    requireObject(serverOptions, 'WebAuthn registration options');
    requireObject(serverOptions.user, 'WebAuthn registration user');
    if (typeof serverOptions.user.id !== 'string' || serverOptions.user.id === '') {
        throw new TypeError('WebAuthn registration user.id must be a non-empty base64url string.');
    }
    const options = {
        ...serverOptions,
        challenge: convertChallenge(serverOptions.challenge),
        user: {
            ...serverOptions.user,
            id: base64UrlToArrayBuffer(serverOptions.user.id),
        },
    };
    if (serverOptions.rp !== null && typeof serverOptions.rp === 'object' && !Array.isArray(serverOptions.rp)) {
        options.rp = {...serverOptions.rp};
    }
    if (serverOptions.authenticatorSelection !== null
        && typeof serverOptions.authenticatorSelection === 'object'
        && !Array.isArray(serverOptions.authenticatorSelection)) {
        options.authenticatorSelection = {...serverOptions.authenticatorSelection};
    }
    if (Array.isArray(serverOptions.pubKeyCredParams)) {
        options.pubKeyCredParams = serverOptions.pubKeyCredParams.map((parameter) => (
            parameter !== null && typeof parameter === 'object' && !Array.isArray(parameter)
                ? {...parameter}
                : parameter
        ));
    }
    if (serverOptions.extensions !== null
        && typeof serverOptions.extensions === 'object'
        && !Array.isArray(serverOptions.extensions)) {
        options.extensions = {...serverOptions.extensions};
    }
    if ('excludeCredentials' in serverOptions) {
        const descriptors = convertCredentialDescriptors(
            serverOptions.excludeCredentials,
            'WebAuthn registration excludeCredentials',
        );
        if (descriptors === null) {
            delete options.excludeCredentials;
        } else {
            options.excludeCredentials = descriptors;
        }
    }
    return options;
}

/**
 * Convert server assertion options to PublicKeyCredentialRequestOptions for
 * navigator.credentials.get().
 *
 * @param {*} serverOptions
 * @returns {object}
 */
export function convertAssertionOptions(serverOptions) {
    requireObject(serverOptions, 'WebAuthn assertion options');
    const options = {
        ...serverOptions,
        challenge: convertChallenge(serverOptions.challenge),
    };
    if (serverOptions.extensions !== null
        && typeof serverOptions.extensions === 'object'
        && !Array.isArray(serverOptions.extensions)) {
        options.extensions = {...serverOptions.extensions};
    }
    if ('allowCredentials' in serverOptions) {
        const descriptors = convertCredentialDescriptors(
            serverOptions.allowCredentials,
            'WebAuthn assertion allowCredentials',
        );
        if (descriptors === null) {
            delete options.allowCredentials;
        } else {
            options.allowCredentials = descriptors;
        }
    }
    return options;
}

function encodeBinaryField(value, label) {
    if (!(value instanceof ArrayBuffer) && !ArrayBuffer.isView(value)) {
        throw new TypeError(`${label} must be an ArrayBuffer or ArrayBufferView.`);
    }
    return bytesToBase64Url(value);
}

function serializeCredentialMetadata(credential) {
    requireObject(credential, 'WebAuthn credential');
    if (typeof credential.id !== 'string' || credential.id === '') {
        throw new TypeError('WebAuthn credential id must be a non-empty string.');
    }
    if (credential.type !== 'public-key') {
        throw new TypeError('WebAuthn credential type must be "public-key".');
    }
    return {
        id: credential.id,
        rawId: encodeBinaryField(credential.rawId, 'WebAuthn credential rawId'),
        type: credential.type,
    };
}

function serializeTransports(response) {
    let transports;
    if (typeof response.getTransports === 'function') {
        transports = response.getTransports();
    } else if (response.transports !== undefined) {
        transports = response.transports;
    } else {
        return null;
    }
    if (transports === undefined || transports === null) {
        return null;
    }
    if (!Array.isArray(transports) || transports.some((transport) => typeof transport !== 'string')) {
        throw new TypeError('WebAuthn transports must be an array of strings.');
    }
    return [...transports];
}

/**
 * Convert a browser registration credential into WebAuthn JSON for the server.
 *
 * @param {*} credential
 * @returns {{
 *   id: string,
 *   rawId: string,
 *   type: string,
 *   response: {clientDataJSON: string, attestationObject: string, transports?: string[]},
 * }}
 */
export function serializeRegistrationCredential(credential) {
    const metadata = serializeCredentialMetadata(credential);
    requireObject(credential.response, 'WebAuthn registration response');
    const response = {
        clientDataJSON: encodeBinaryField(credential.response.clientDataJSON, 'clientDataJSON'),
        attestationObject: encodeBinaryField(credential.response.attestationObject, 'attestationObject'),
    };
    const transports = serializeTransports(credential.response);
    if (transports !== null) {
        response.transports = transports;
    }
    return {...metadata, response};
}

/**
 * Convert a browser assertion credential into WebAuthn JSON for the server.
 *
 * @param {*} credential
 * @returns {{
 *   id: string,
 *   rawId: string,
 *   type: string,
 *   response: {
 *     clientDataJSON: string,
 *     authenticatorData: string,
 *     signature: string,
 *     userHandle?: string,
 *   },
 * }}
 */
export function serializeAssertionCredential(credential) {
    const metadata = serializeCredentialMetadata(credential);
    requireObject(credential.response, 'WebAuthn assertion response');
    const response = {
        clientDataJSON: encodeBinaryField(credential.response.clientDataJSON, 'clientDataJSON'),
        authenticatorData: encodeBinaryField(credential.response.authenticatorData, 'authenticatorData'),
        signature: encodeBinaryField(credential.response.signature, 'signature'),
    };
    if (credential.response.userHandle !== null && credential.response.userHandle !== undefined) {
        response.userHandle = encodeBinaryField(credential.response.userHandle, 'userHandle');
    }
    return {...metadata, response};
}

function providerMethod(provider, name) {
    if (provider === null
        || (typeof provider !== 'object' && typeof provider !== 'function')
        || typeof provider[name] !== 'function') {
        throw unsupportedError();
    }
    return provider[name].bind(provider);
}

function browserCredentialOptions(publicKey, signal) {
    const options = {publicKey};
    if (signal !== null && signal !== undefined) {
        options.signal = signal;
    }
    return options;
}

/**
 * Run a registration ceremony through a credentials provider and serialize
 * the result to WebAuthn JSON. The provider receives {publicKey, signal?}.
 *
 * @param {*} serverOptions Server registration options with base64url fields.
 * @param {{provider?: {create: Function, get: Function}, signal?: AbortSignal|null}} [options]
 * @returns {Promise<object>}
 */
export async function createWebAuthnCredential(serverOptions, {
    provider = defaultCredentialProvider,
    signal = null,
} = {}) {
    try {
        if (signal?.aborted) {
            throw cancelledError();
        }
        const publicKey = convertRegistrationOptions(serverOptions);
        const create = providerMethod(provider, 'create');
        const credential = await create(browserCredentialOptions(publicKey, signal));
        if (signal?.aborted) {
            throw cancelledError();
        }
        return serializeRegistrationCredential(credential);
    } catch (error) {
        throw mapWebAuthnError(error);
    }
}

/**
 * Run an assertion ceremony through a credentials provider and serialize the
 * result to WebAuthn JSON. The provider receives {publicKey, signal?}.
 *
 * @param {*} serverOptions Server assertion options with base64url fields.
 * @param {{provider?: {create: Function, get: Function}, signal?: AbortSignal|null}} [options]
 * @returns {Promise<object>}
 */
export async function getWebAuthnAssertion(serverOptions, {
    provider = defaultCredentialProvider,
    signal = null,
} = {}) {
    try {
        if (signal?.aborted) {
            throw cancelledError();
        }
        const publicKey = convertAssertionOptions(serverOptions);
        const get = providerMethod(provider, 'get');
        const credential = await get(browserCredentialOptions(publicKey, signal));
        if (signal?.aborted) {
            throw cancelledError();
        }
        return serializeAssertionCredential(credential);
    } catch (error) {
        throw mapWebAuthnError(error);
    }
}
