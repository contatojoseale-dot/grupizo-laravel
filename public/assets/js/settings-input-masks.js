(() => {
  'use strict';

  const digitsOnly = (value, limit) => String(value ?? '').replace(/\D/g, '').slice(0, limit);

  const formatDocument = (value) => {
    const digits = digitsOnly(value, 14);
    if (digits.length <= 11) {
      return digits
        .replace(/^(\d{3})(\d)/, '$1.$2')
        .replace(/^(\d{3})\.(\d{3})(\d)/, '$1.$2.$3')
        .replace(/\.(\d{3})(\d)/, '.$1-$2');
    }
    return digits
      .replace(/^(\d{2})(\d)/, '$1.$2')
      .replace(/^(\d{2})\.(\d{3})(\d)/, '$1.$2.$3')
      .replace(/\.(\d{3})(\d)/, '.$1/$2')
      .replace(/(\/\d{4})(\d)/, '$1-$2');
  };

  const formatBrazilianPhone = (digits) => {
    const local = digits.slice(0, 11);
    if (local.length === 0) return '';
    if (local.length <= 2) return `(${local}`;
    const area = local.slice(0, 2);
    const subscriber = local.slice(2);
    if (subscriber.length <= 4) return `(${area}) ${subscriber}`;
    const prefixLength = local.length === 11 ? 5 : 4;
    return `(${area}) ${subscriber.slice(0, prefixLength)}-${subscriber.slice(prefixLength)}`;
  };

  const formatPhone = (value) => {
    const digits = digitsOnly(value, 15);
    if (digits.startsWith('55') && digits.length > 11) {
      return `+55 ${formatBrazilianPhone(digits.slice(2))}`;
    }
    if (digits.length <= 11) return formatBrazilianPhone(digits);
    return `+${digits.slice(0, 3)} ${digits.slice(3, 7)} ${digits.slice(7, 11)} ${digits.slice(11)}`.trim();
  };

  const bindMask = (input, formatter, placeholder) => {
    if (!(input instanceof HTMLInputElement)) return;
    input.placeholder ||= placeholder;
    input.addEventListener('input', () => {
      input.value = formatter(input.value);
      input.setSelectionRange(input.value.length, input.value.length);
    });
    input.value = formatter(input.value);
  };

  document.querySelectorAll('.settings-content input[name="document"]').forEach((input) => {
    bindMask(input, formatDocument, '00.000.000/0000-00');
  });
  document.querySelectorAll('.settings-content input[name="phone"]').forEach((input) => {
    bindMask(input, formatPhone, '(11) 99999-9999');
  });
})();
