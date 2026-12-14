import assert from 'node:assert/strict';
import { assertQuResponse } from '../AppData/CloudAutomation/qu-response-check.mjs';
assert.doesNotThrow(() => assertQuResponse({ status: () => 200 }));
assert.doesNotThrow(() => assertQuResponse(null));
assert.throws(() => assertQuResponse({ status: () => 403 }), /HTTP 403.*blocked before login/);
assert.throws(() => assertQuResponse({ status: () => 503 }), /HTTP 503.*availability/);
console.log('QU HTTP response classification tests passed.');
