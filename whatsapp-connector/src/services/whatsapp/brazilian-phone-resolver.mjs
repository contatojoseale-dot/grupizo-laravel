const normalizedPhone = (value) => typeof value === 'string' || typeof value === 'number'
  ? String(value).replace(/@.*$/u, '').replace(/:\d+$/u, '').replace(/\D+/gu, '')
  : '';

export const isBrazilianMobileWithNinthDigit = (value) => (
  /^55[1-9]\d9\d{8}$/u.test(normalizedPhone(value))
);

export const isBrazilianMobileWithoutNinthDigit = (value) => (
  /^55[1-9]\d[6-9]\d{7}$/u.test(normalizedPhone(value))
);

// Used only for identity comparison. The original value remains canonical.
export const equivalentBrazilianPhones = (value) => {
  const phone = normalizedPhone(value);
  if (phone === '') return [];
  if (isBrazilianMobileWithNinthDigit(phone)) {
    return [phone, `${phone.slice(0, 4)}${phone.slice(5)}`];
  }
  if (isBrazilianMobileWithoutNinthDigit(phone)) {
    return [phone, `${phone.slice(0, 4)}9${phone.slice(4)}`];
  }
  return [phone];
};

export const areEquivalentWhatsAppPhones = (left, right) => {
  const rightPhone = normalizedPhone(right);
  return rightPhone !== '' && equivalentBrazilianPhones(left).includes(rightPhone);
};

export const whatsAppPhoneIdentityKey = (value) => {
  const phone = normalizedPhone(value);
  if (isBrazilianMobileWithoutNinthDigit(phone)) {
    return `${phone.slice(0, 4)}9${phone.slice(4)}`;
  }
  return phone;
};

const registeredResult = (availability) => {
  if (!Array.isArray(availability)) return null;
  const entry = availability.find((item) => item?.exists === true);
  if (!entry) return null;
  const jid = typeof entry.jid === 'string' && entry.jid.endsWith('@s.whatsapp.net')
    ? entry.jid.replace(/:\d+(?=@s\.whatsapp\.net$)/u, '')
    : null;
  return { jid };
};

/**
 * Resolve um telefone para o identificador aceito pelo WhatsApp. A alternativa
 * brasileira sem o nono dígito só é consultada depois da rejeição do valor
 * original e nunca substitui o telefone canônico retornado ao sistema.
 */
export const resolveRegisteredWhatsAppPhone = async (socket, value) => {
  const canonicalPhone = normalizedPhone(value);
  if (!/^[0-9]{10,15}$/u.test(canonicalPhone)) {
    const error = new Error('Invalid WhatsApp phone number.');
    error.statusCode = 422;
    throw error;
  }

  const candidates = [canonicalPhone];
  if (isBrazilianMobileWithNinthDigit(canonicalPhone)) {
    candidates.push(`${canonicalPhone.slice(0, 4)}${canonicalPhone.slice(5)}`);
  }

  if (typeof socket?.onWhatsApp !== 'function') {
    return {
      canonicalPhone,
      normalizedPhone: canonicalPhone,
      whatsappPhone: canonicalPhone,
      jid: `${canonicalPhone}@s.whatsapp.net`,
      registered: null,
      usedFallback: false,
    };
  }

  for (let index = 0; index < candidates.length; index += 1) {
    const candidate = candidates[index];
    const requestedJid = `${candidate}@s.whatsapp.net`;
    const match = registeredResult(await socket.onWhatsApp(requestedJid));
    if (match) {
      const jid = match.jid ?? requestedJid;
      return {
        canonicalPhone,
        normalizedPhone: canonicalPhone,
        whatsappPhone: normalizedPhone(jid) || candidate,
        jid,
        registered: true,
        usedFallback: index > 0,
      };
    }
  }

  return {
    canonicalPhone,
    normalizedPhone: canonicalPhone,
    whatsappPhone: null,
    jid: null,
    registered: false,
    usedFallback: false,
  };
};
