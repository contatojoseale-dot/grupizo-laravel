import assert from 'node:assert/strict';
import {
  areEquivalentWhatsAppPhones,
  equivalentBrazilianPhones,
  resolveRegisteredWhatsAppPhone,
  whatsAppPhoneIdentityKey,
} from '../src/services/whatsapp/brazilian-phone-resolver.mjs';

const socketWithAvailability = (registeredPhones) => {
  const calls = [];
  return {
    calls,
    socket: {
      onWhatsApp: async (jid) => {
        calls.push(jid);
        return [{ jid, exists: registeredPhones.has(jid.replace('@s.whatsapp.net', '')) }];
      },
    },
  };
};

{
  const mock = socketWithAvailability(new Set(['5516991234567']));
  const result = await resolveRegisteredWhatsAppPhone(mock.socket, '5516991234567');
  assert.equal(result.jid, '5516991234567@s.whatsapp.net');
  assert.equal(result.usedFallback, false);
  assert.deepEqual(mock.calls, ['5516991234567@s.whatsapp.net']);
}

{
  const mock = socketWithAvailability(new Set(['551691234567']));
  const result = await resolveRegisteredWhatsAppPhone(mock.socket, '5516991234567');
  assert.equal(result.canonicalPhone, '5516991234567');
  assert.equal(result.whatsappPhone, '551691234567');
  assert.equal(result.jid, '551691234567@s.whatsapp.net');
  assert.equal(result.usedFallback, true);
  assert.deepEqual(mock.calls, [
    '5516991234567@s.whatsapp.net',
    '551691234567@s.whatsapp.net',
  ]);
}

{
  const fixedLine = socketWithAvailability(new Set());
  const result = await resolveRegisteredWhatsAppPhone(fixedLine.socket, '551633334444');
  assert.equal(result.registered, false);
  assert.deepEqual(equivalentBrazilianPhones('551633334444'), ['551633334444']);
  assert.deepEqual(fixedLine.calls, ['551633334444@s.whatsapp.net']);
}

{
  const international = socketWithAvailability(new Set());
  await resolveRegisteredWhatsAppPhone(international.socket, '12025550123');
  assert.deepEqual(equivalentBrazilianPhones('12025550123'), ['12025550123']);
  assert.deepEqual(international.calls, ['12025550123@s.whatsapp.net']);
}

assert.equal(areEquivalentWhatsAppPhones('5516991234567', '551691234567'), true);
assert.equal(areEquivalentWhatsAppPhones('551633334444', '551693334444'), false);
assert.equal(whatsAppPhoneIdentityKey('5516991234567'), whatsAppPhoneIdentityKey('551691234567'));

console.log('WhatsApp Brazilian phone resolver: OK');
