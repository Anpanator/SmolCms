import {
    assertDeepEqual,
    assertEqual,
    assertFalse,
    assertNotEqual,
    assertRejects,
    assertThrows,
    assertTrue,
} from './assert.js';
import {
    WebAuthnError,
    WebAuthnErrorCode,
    arrayBufferToBase64Url,
    base64UrlToArrayBuffer,
    base64UrlToBytes,
    bytesToBase64Url,
    convertAssertionOptions,
    convertRegistrationOptions,
    createCredentialProvider,
    createWebAuthnCredential,
    getWebAuthnAssertion,
    getWebAuthnSupport,
    isWebAuthnSupported,
    mapWebAuthnError,
    serializeAssertionCredential,
    serializeRegistrationCredential,
} from '../../public/js/webauthn.js';

function buffer(...values) {
    return Uint8Array.from(values).buffer;
}

function byteValues(value) {
    return [...new Uint8Array(value)];
}

function registrationCredential({
    id = 'AQID',
    rawId = buffer(1, 2, 3),
    transports = ['usb', 'nfc'],
    includeGetTransports = true,
} = {}) {
    const response = {
        clientDataJSON: buffer(4, 5, 6),
        attestationObject: buffer(7, 8, 9),
    };
    if (includeGetTransports) {
        response.getTransports = () => transports;
    }
    return {
        id,
        rawId,
        type: 'public-key',
        response,
    };
}

function assertionCredential({
    id = 'AQID',
    rawId = buffer(1, 2, 3),
    userHandle = buffer(10, 11),
} = {}) {
    return {
        id,
        rawId,
        type: 'public-key',
        response: {
            clientDataJSON: buffer(4, 5, 6),
            authenticatorData: buffer(7, 8),
            signature: buffer(9, 10, 11),
            userHandle,
        },
    };
}

function registrationServerOptions() {
    return {
        challenge: 'AQIDBA',
        rp: {name: 'SmolCms', id: 'localhost'},
        user: {id: 'BwgJ', name: 'alice', displayName: 'Alice'},
        pubKeyCredParams: [{type: 'public-key', alg: -7}, {type: 'public-key', alg: -257}],
        timeout: 60000,
        attestation: 'none',
        authenticatorSelection: {
            residentKey: 'discouraged',
            requireResidentKey: false,
            userVerification: 'preferred',
        },
        excludeCredentials: [
            {id: 'CgsM', type: 'public-key', transports: ['usb', 'internal']},
            {id: 'DQ4P'},
        ],
    };
}

function assertionServerOptions() {
    return {
        challenge: 'AQIDBA',
        rpId: 'localhost',
        timeout: 60000,
        userVerification: 'preferred',
        allowCredentials: [
            {id: 'CgsM', type: 'public-key', transports: ['usb']},
            {id: 'DQ4P'},
        ],
    };
}

export function testBase64UrlEmptyRoundTrips() {
    assertEqual(bytesToBase64Url(new Uint8Array(0)), '');
    assertEqual(bytesToBase64Url(new ArrayBuffer(0)), '');
    assertEqual(base64UrlToBytes('').length, 0);
    assertEqual(base64UrlToArrayBuffer('').byteLength, 0);
}

export function testBase64UrlKnownValuesAndRoundTrips() {
    assertEqual(bytesToBase64Url(new TextEncoder().encode('hello')), 'aGVsbG8');
    assertEqual(bytesToBase64Url(new TextEncoder().encode('foobar')), 'Zm9vYmFy');
    assertEqual(bytesToBase64Url(buffer(251, 255)), '-_8');
    assertDeepEqual(byteValues(base64UrlToBytes('aGVsbG8')), [...new TextEncoder().encode('hello')]);
    assertDeepEqual(byteValues(base64UrlToBytes('-_8')), [251, 255]);

    for (let length = 0; length <= 24; length++) {
        const bytes = Uint8Array.from({length}, (_, index) => (index * 37 + 11) & 0xff);
        const encoded = bytesToBase64Url(bytes);
        assertFalse(encoded.includes('='), `encoded value ${encoded} must be unpadded`);
        assertDeepEqual(byteValues(base64UrlToBytes(encoded)), [...bytes]);
    }
}

export function testBase64UrlArrayBufferConversions() {
    const bytes = base64UrlToBytes('AQID');
    assertTrue(bytes instanceof Uint8Array);
    assertDeepEqual([...bytes], [1, 2, 3]);
    const arrayBuffer = base64UrlToArrayBuffer('AQID');
    assertTrue(arrayBuffer instanceof ArrayBuffer);
    assertDeepEqual(byteValues(arrayBuffer), [1, 2, 3]);
    assertEqual(arrayBufferToBase64Url(arrayBuffer), 'AQID');
    assertEqual(bytesToBase64Url(bytes), 'AQID');

    const backing = Uint8Array.from([0, 1, 2, 3, 4]);
    const view = backing.subarray(1, 4);
    assertEqual(bytesToBase64Url(view), 'AQID');
    assertEqual(arrayBufferToBase64Url(new DataView(backing.buffer, 1, 3)), 'AQID');
}

export function testBase64UrlRejectsInvalidInput() {
    assertThrows(() => base64UrlToBytes('AQID='));
    assertThrows(() => base64UrlToBytes('AQ ID'));
    assertThrows(() => base64UrlToBytes('AQID\n'));
    assertThrows(() => base64UrlToBytes('AQ+/'));
    assertThrows(() => base64UrlToBytes('AQ*D'));
    assertThrows(() => base64UrlToBytes('A'));
    assertThrows(() => base64UrlToBytes('AB'));
    assertThrows(() => base64UrlToBytes('AAB'));
    assertThrows(() => base64UrlToBytes(null));
    assertThrows(() => base64UrlToBytes(123));
    assertThrows(() => base64UrlToBytes(new Uint8Array([1, 2, 3])));
    assertThrows(() => base64UrlToArrayBuffer('AQID='));
}

export function testBytesToBase64UrlRejectsInvalidInput() {
    assertThrows(() => bytesToBase64Url('AQID'));
    assertThrows(() => bytesToBase64Url([1, 2, 3]));
    assertThrows(() => bytesToBase64Url(null));
    assertThrows(() => bytesToBase64Url(undefined));
}

export function testFeatureDetectionRequiresAllWebAuthnApis() {
    const supported = {
        PublicKeyCredential: function PublicKeyCredential() {},
        navigator: {credentials: {create() {}, get() {}}},
    };
    assertTrue(isWebAuthnSupported(supported));
    assertDeepEqual(getWebAuthnSupport(supported), {
        supported: true,
        status: 'supported',
        hasPublicKeyCredential: true,
        hasCreate: true,
        hasGet: true,
    });

    assertFalse(isWebAuthnSupported({navigator: {credentials: {create() {}, get() {}}}}));
    assertFalse(isWebAuthnSupported({PublicKeyCredential: function PublicKeyCredential() {}}));
    assertFalse(isWebAuthnSupported({
        PublicKeyCredential: function PublicKeyCredential() {},
        navigator: {credentials: {get() {}}},
    }));
    assertFalse(isWebAuthnSupported({
        PublicKeyCredential: function PublicKeyCredential() {},
        navigator: {credentials: {create() {}}},
    }));
    assertFalse(isWebAuthnSupported(null));
    assertEqual(getWebAuthnSupport({
        PublicKeyCredential: function PublicKeyCredential() {},
        navigator: {credentials: {create() {}}},
    }).status, 'unsupported');
}

export function testFeatureDetectionToleratesThrowingGetters() {
    const throwingEnvironment = {};
    Object.defineProperty(throwingEnvironment, 'PublicKeyCredential', {
        get() {
            throw new Error('blocked');
        },
    });
    const support = getWebAuthnSupport(throwingEnvironment);
    assertFalse(support.supported);
    assertEqual(support.status, 'unsupported');
    assertFalse(isWebAuthnSupported(throwingEnvironment));
}

export function testRegistrationOptionsConvertBinaryFieldsAndTransports() {
    const input = registrationServerOptions();
    const options = convertRegistrationOptions(input);

    assertTrue(options.challenge instanceof ArrayBuffer);
    assertDeepEqual(byteValues(options.challenge), [1, 2, 3, 4]);
    assertTrue(options.user.id instanceof ArrayBuffer);
    assertDeepEqual(byteValues(options.user.id), [7, 8, 9]);
    assertEqual(options.user.name, 'alice');
    assertEqual(options.user.displayName, 'Alice');
    assertEqual(options.rp.name, 'SmolCms');
    assertEqual(options.timeout, 60000);
    assertEqual(options.attestation, 'none');
    assertEqual(options.authenticatorSelection.residentKey, 'discouraged');
    assertDeepEqual(options.pubKeyCredParams, input.pubKeyCredParams);

    assertEqual(options.excludeCredentials.length, 2);
    assertTrue(options.excludeCredentials[0].id instanceof ArrayBuffer);
    assertDeepEqual(byteValues(options.excludeCredentials[0].id), [10, 11, 12]);
    assertEqual(options.excludeCredentials[0].type, 'public-key');
    assertDeepEqual(options.excludeCredentials[0].transports, ['usb', 'internal']);
    assertNotEqual(options.excludeCredentials[0].transports, input.excludeCredentials[0].transports);
    assertTrue(options.excludeCredentials[1].id instanceof ArrayBuffer);
    assertEqual(options.excludeCredentials[1].type, 'public-key');
    assertFalse('transports' in options.excludeCredentials[1]);

    assertEqual(typeof input.challenge, 'string', 'input challenge must not be mutated');
    assertEqual(typeof input.user.id, 'string', 'input user id must not be mutated');
    assertEqual(typeof input.excludeCredentials[0].id, 'string', 'input descriptor id must not be mutated');
}

export function testRegistrationOptionsHandleNullTransportsAndRejectInvalidShape() {
    const options = convertRegistrationOptions({
        challenge: 'AQIDBA',
        user: {id: 'BwgJ', name: 'alice'},
        excludeCredentials: [
            {id: 'CgsM', transports: null},
            {id: 'DQ4P', transports: []},
        ],
    });
    assertFalse('transports' in options.excludeCredentials[0]);
    assertDeepEqual(options.excludeCredentials[1].transports, []);

    assertThrows(() => convertRegistrationOptions(null));
    assertThrows(() => convertRegistrationOptions([]));
    assertThrows(() => convertRegistrationOptions({user: {id: 'BwgJ'}}));
    assertThrows(() => convertRegistrationOptions({challenge: '', user: {id: 'BwgJ'}}));
    assertThrows(() => convertRegistrationOptions({challenge: 'AQ=', user: {id: 'BwgJ'}}));
    assertThrows(() => convertRegistrationOptions({challenge: 'AQIDBA'}));
    assertThrows(() => convertRegistrationOptions({challenge: 'AQIDBA', user: {id: ''}}));
    assertThrows(() => convertRegistrationOptions({
        challenge: 'AQIDBA',
        user: {id: 'BwgJ'},
        excludeCredentials: 'not-an-array',
    }));
    assertThrows(() => convertRegistrationOptions({
        challenge: 'AQIDBA',
        user: {id: 'BwgJ'},
        excludeCredentials: [{id: 'CgsM', type: 'not-public-key'}],
    }));
    assertThrows(() => convertRegistrationOptions({
        challenge: 'AQIDBA',
        user: {id: 'BwgJ'},
        excludeCredentials: [{id: 'CgsM', transports: 'usb'}],
    }));
    assertThrows(() => convertRegistrationOptions({
        challenge: 'AQIDBA',
        user: {id: 'BwgJ'},
        excludeCredentials: [{id: 'CgsM', transports: [1]}],
    }));
}

export function testAssertionOptionsConvertChallengeAndAllowCredentials() {
    const input = assertionServerOptions();
    const options = convertAssertionOptions(input);

    assertTrue(options.challenge instanceof ArrayBuffer);
    assertDeepEqual(byteValues(options.challenge), [1, 2, 3, 4]);
    assertEqual(options.rpId, 'localhost');
    assertEqual(options.timeout, 60000);
    assertEqual(options.userVerification, 'preferred');
    assertEqual(options.allowCredentials.length, 2);
    assertTrue(options.allowCredentials[0].id instanceof ArrayBuffer);
    assertDeepEqual(byteValues(options.allowCredentials[0].id), [10, 11, 12]);
    assertDeepEqual(options.allowCredentials[0].transports, ['usb']);
    assertEqual(options.allowCredentials[1].type, 'public-key');
    assertFalse('transports' in options.allowCredentials[1]);
    assertEqual(typeof input.challenge, 'string');
    assertEqual(typeof input.allowCredentials[0].id, 'string');

    const withoutDescriptors = convertAssertionOptions({challenge: 'AQIDBA', allowCredentials: null});
    assertFalse('allowCredentials' in withoutDescriptors);
    const emptyDescriptors = convertAssertionOptions({challenge: 'AQIDBA', allowCredentials: []});
    assertDeepEqual(emptyDescriptors.allowCredentials, []);
}

export function testAssertionOptionsRejectInvalidShape() {
    assertThrows(() => convertAssertionOptions(null));
    assertThrows(() => convertAssertionOptions({}));
    assertThrows(() => convertAssertionOptions({challenge: ''}));
    assertThrows(() => convertAssertionOptions({challenge: 'AQIDBA', allowCredentials: {}}));
    assertThrows(() => convertAssertionOptions({challenge: 'AQIDBA', allowCredentials: [{}]}));
    assertThrows(() => convertAssertionOptions({
        challenge: 'AQIDBA',
        allowCredentials: [{id: 'CgsM', type: 'other'}],
    }));
    assertThrows(() => convertAssertionOptions({
        challenge: 'AQIDBA',
        allowCredentials: [{id: 'CgsM', transports: [false]}],
    }));
}

export function testSerializeRegistrationCredentialShape() {
    const credential = registrationCredential();
    const serialized = serializeRegistrationCredential(credential);

    assertDeepEqual(serialized, {
        id: 'AQID',
        rawId: 'AQID',
        type: 'public-key',
        response: {
            clientDataJSON: 'BAUG',
            attestationObject: 'BwgJ',
            transports: ['usb', 'nfc'],
        },
    });
    assertNotEqual(serialized.response.transports, credential.response.getTransports());
}

export function testSerializeRegistrationCredentialTransportsVariants() {
    const withoutApi = registrationCredential({includeGetTransports: false});
    const omitted = serializeRegistrationCredential(withoutApi);
    assertFalse('transports' in omitted.response);

    const fallback = registrationCredential({includeGetTransports: false});
    fallback.response.transports = ['internal'];
    assertDeepEqual(serializeRegistrationCredential(fallback).response.transports, ['internal']);

    const empty = serializeRegistrationCredential(registrationCredential({transports: []}));
    assertDeepEqual(empty.response.transports, []);
    const nullTransports = serializeRegistrationCredential(registrationCredential({transports: null}));
    assertFalse('transports' in nullTransports.response);
    assertThrows(() => serializeRegistrationCredential(registrationCredential({transports: 'usb'})));
    assertThrows(() => serializeRegistrationCredential(registrationCredential({transports: [1]})));
}

export function testSerializeAssertionCredentialShape() {
    const serialized = serializeAssertionCredential(assertionCredential());
    assertDeepEqual(serialized, {
        id: 'AQID',
        rawId: 'AQID',
        type: 'public-key',
        response: {
            clientDataJSON: 'BAUG',
            authenticatorData: 'Bwg',
            signature: 'CQoL',
            userHandle: 'Cgs',
        },
    });

    const withoutUserHandle = serializeAssertionCredential(assertionCredential({userHandle: null}));
    assertFalse('userHandle' in withoutUserHandle.response);
    const undefinedCredential = assertionCredential();
    undefinedCredential.response.userHandle = undefined;
    const undefinedUserHandle = serializeAssertionCredential(undefinedCredential);
    assertFalse('userHandle' in undefinedUserHandle.response);
    const emptyUserHandle = serializeAssertionCredential(assertionCredential({userHandle: new ArrayBuffer(0)}));
    assertEqual(emptyUserHandle.response.userHandle, '');
}

export function testSerializeCredentialRejectsInvalidInput() {
    assertThrows(() => serializeRegistrationCredential(null));
    assertThrows(() => serializeRegistrationCredential({...registrationCredential(), type: 'password'}));
    assertThrows(() => serializeRegistrationCredential({...registrationCredential(), id: ''}));
    assertThrows(() => serializeRegistrationCredential({...registrationCredential(), rawId: 'AQID'}));
    assertThrows(() => serializeRegistrationCredential({...registrationCredential(), response: null}));
    assertThrows(() => serializeRegistrationCredential({
        ...registrationCredential(),
        response: {clientDataJSON: 'BAUG', attestationObject: buffer(1)},
    }));
    assertThrows(() => serializeAssertionCredential({
        ...assertionCredential(),
        response: {
            clientDataJSON: buffer(1),
            authenticatorData: buffer(2),
            signature: 'not-bytes',
        },
    }));
    assertThrows(() => serializeAssertionCredential({
        ...assertionCredential(),
        response: {
            clientDataJSON: buffer(1),
            authenticatorData: buffer(2),
            signature: buffer(3),
            userHandle: 'not-bytes',
        },
    }));
}

export async function testCreateWrapperUsesFakeProviderAndSerializes() {
    const calls = [];
    const provider = {
        create(options) {
            calls.push(options);
            return Promise.resolve(registrationCredential());
        },
        get() {
            throw new Error('unexpected get call');
        },
    };
    const signal = new AbortController().signal;
    const serialized = await createWebAuthnCredential(registrationServerOptions(), {provider, signal});

    assertEqual(calls.length, 1);
    assertTrue(calls[0].publicKey.challenge instanceof ArrayBuffer);
    assertDeepEqual(byteValues(calls[0].publicKey.challenge), [1, 2, 3, 4]);
    assertTrue(calls[0].publicKey.user.id instanceof ArrayBuffer);
    assertDeepEqual(byteValues(calls[0].publicKey.user.id), [7, 8, 9]);
    assertTrue(calls[0].publicKey.excludeCredentials[0].id instanceof ArrayBuffer);
    assertDeepEqual(calls[0].publicKey.excludeCredentials[0].transports, ['usb', 'internal']);
    assertEqual(calls[0].signal, signal);
    assertDeepEqual(serialized, {
        id: 'AQID',
        rawId: 'AQID',
        type: 'public-key',
        response: {
            clientDataJSON: 'BAUG',
            attestationObject: 'BwgJ',
            transports: ['usb', 'nfc'],
        },
    });

    const callsWithoutSignal = [];
    await createWebAuthnCredential(registrationServerOptions(), {
        provider: {
            create(options) {
                callsWithoutSignal.push(options);
                return registrationCredential();
            },
        },
    });
    assertFalse('signal' in callsWithoutSignal[0]);
}

export async function testGetWrapperUsesFakeProviderAndSerializes() {
    const calls = [];
    const provider = {
        create() {
            throw new Error('unexpected create call');
        },
        get(options) {
            calls.push(options);
            return Promise.resolve(assertionCredential());
        },
    };
    const serialized = await getWebAuthnAssertion(assertionServerOptions(), {provider});

    assertEqual(calls.length, 1);
    assertTrue(calls[0].publicKey.challenge instanceof ArrayBuffer);
    assertDeepEqual(byteValues(calls[0].publicKey.challenge), [1, 2, 3, 4]);
    assertTrue(calls[0].publicKey.allowCredentials[0].id instanceof ArrayBuffer);
    assertDeepEqual(byteValues(calls[0].publicKey.allowCredentials[0].id), [10, 11, 12]);
    assertDeepEqual(calls[0].publicKey.allowCredentials[0].transports, ['usb']);
    assertDeepEqual(serialized, {
        id: 'AQID',
        rawId: 'AQID',
        type: 'public-key',
        response: {
            clientDataJSON: 'BAUG',
            authenticatorData: 'Bwg',
            signature: 'CQoL',
            userHandle: 'Cgs',
        },
    });
}

export async function testWrappersHonorAbortedSignal() {
    let called = false;
    const provider = {
        create() {
            called = true;
            return Promise.resolve(registrationCredential());
        },
        get() {
            called = true;
            return Promise.resolve(assertionCredential());
        },
    };
    const controller = new AbortController();
    controller.abort();

    const createError = await assertRejects(
        () => createWebAuthnCredential(registrationServerOptions(), {provider, signal: controller.signal}),
        (error) => error instanceof WebAuthnError && error.code === WebAuthnErrorCode.CANCELLED,
    );
    assertEqual(createError.name, 'WebAuthnError');
    assertFalse(called, 'provider must not be called after abort');

    const lateController = new AbortController();
    const lateProvider = {
        create() {
            lateController.abort();
            return registrationCredential();
        },
    };
    const lateError = await assertRejects(
        () => createWebAuthnCredential(registrationServerOptions(), {
            provider: lateProvider,
            signal: lateController.signal,
        }),
        (error) => error instanceof WebAuthnError && error.code === WebAuthnErrorCode.CANCELLED,
    );
    assertEqual(lateError.name, 'WebAuthnError');
}

export function testMapWebAuthnErrorClassifiesFailures() {
    const cancelled = mapWebAuthnError(new DOMException('cancel', 'NotAllowedError'));
    assertTrue(cancelled instanceof WebAuthnError);
    assertEqual(cancelled.code, WebAuthnErrorCode.CANCELLED);
    assertEqual(cancelled.name, 'WebAuthnError');
    assertTrue(cancelled.cause instanceof DOMException);

    const aborted = mapWebAuthnError(new DOMException('abort', 'AbortError'));
    assertEqual(aborted.code, WebAuthnErrorCode.CANCELLED);
    const unsupported = mapWebAuthnError(new DOMException('no', 'NotSupportedError'));
    assertEqual(unsupported.code, WebAuthnErrorCode.UNSUPPORTED);
    const failed = mapWebAuthnError(new Error('boom'));
    assertEqual(failed.code, WebAuthnErrorCode.FAILED);
    assertEqual(failed.cause.message, 'boom');
    assertEqual(mapWebAuthnError(null).code, WebAuthnErrorCode.FAILED);
    assertEqual(mapWebAuthnError('broken').code, WebAuthnErrorCode.FAILED);

    const existing = new WebAuthnError(WebAuthnErrorCode.UNSUPPORTED, 'custom');
    assertEqual(mapWebAuthnError(existing), existing);
}

export async function testWrappersMapProviderErrors() {
    const cancellationError = await assertRejects(
        () => createWebAuthnCredential(registrationServerOptions(), {
            provider: {
                create() {
                    return Promise.reject(new DOMException('cancel', 'NotAllowedError'));
                },
            },
        }),
        (error) => error instanceof WebAuthnError && error.code === WebAuthnErrorCode.CANCELLED,
    );
    assertTrue(cancellationError.cause instanceof DOMException);

    const failureError = await assertRejects(
        () => getWebAuthnAssertion(assertionServerOptions(), {
            provider: {
                get() {
                    return Promise.reject(new DOMException('bad', 'SecurityError'));
                },
            },
        }),
        (error) => error instanceof WebAuthnError && error.code === WebAuthnErrorCode.FAILED,
    );
    assertEqual(failureError.name, 'WebAuthnError');

    await assertRejects(
        () => getWebAuthnAssertion(assertionServerOptions(), {provider: {}}),
        (error) => error instanceof WebAuthnError && error.code === WebAuthnErrorCode.UNSUPPORTED,
    );
    await assertRejects(
        () => createWebAuthnCredential(registrationServerOptions(), {provider: null}),
        (error) => error instanceof WebAuthnError && error.code === WebAuthnErrorCode.UNSUPPORTED,
    );
}

export async function testCredentialProviderWrapsEnvironmentAndDetectsUnsupported() {
    const calls = [];
    const credential = registrationCredential();
    const assertion = assertionCredential();
    const environment = {
        PublicKeyCredential: function PublicKeyCredential() {},
        navigator: {
            credentials: {
                create(options) {
                    calls.push(['create', options]);
                    return Promise.resolve(credential);
                },
                get(options) {
                    calls.push(['get', options]);
                    return Promise.resolve(assertion);
                },
            },
        },
    };
    const provider = createCredentialProvider(environment);
    const createOptions = {publicKey: {challenge: new ArrayBuffer(1)}};
    assertEqual(await provider.create(createOptions), credential);
    assertEqual(await provider.get(createOptions), assertion);
    assertEqual(calls.length, 2);
    assertEqual(calls[0][0], 'create');
    assertEqual(calls[0][1], createOptions);
    assertEqual(calls[1][0], 'get');
    assertEqual(calls[1][1], createOptions);

    const unsupportedProvider = createCredentialProvider({
        PublicKeyCredential: function PublicKeyCredential() {},
        navigator: {credentials: {}},
    });
    await assertRejects(
        () => createWebAuthnCredential(registrationServerOptions(), {provider: unsupportedProvider}),
        (error) => error instanceof WebAuthnError && error.code === WebAuthnErrorCode.UNSUPPORTED,
    );
    await assertRejects(
        () => getWebAuthnAssertion(assertionServerOptions(), {provider: unsupportedProvider}),
        (error) => error instanceof WebAuthnError && error.code === WebAuthnErrorCode.UNSUPPORTED,
    );
}

export async function testImportingWebAuthnModuleHasNoSideEffects() {
    const beforeGlobals = new Set(Object.getOwnPropertyNames(window));
    const beforeTitle = document.title;
    const beforeBodyChildren = document.body.childNodes.length;
    const moduleUrl = new URL('../../public/js/webauthn.js?import-side-effects-check', import.meta.url).href;
    const imported = await import(moduleUrl);
    const addedGlobals = Object.getOwnPropertyNames(window).filter((name) => !beforeGlobals.has(name));
    assertDeepEqual(addedGlobals, []);
    assertEqual(document.title, beforeTitle);
    assertEqual(document.body.childNodes.length, beforeBodyChildren);
    assertEqual(typeof imported.createWebAuthnCredential, 'function');
    assertEqual(typeof imported.getWebAuthnAssertion, 'function');
    assertEqual(typeof imported.isWebAuthnSupported, 'function');
}
