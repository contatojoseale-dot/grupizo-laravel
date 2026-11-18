document.querySelectorAll('[data-toggle-password]').forEach((button) => {
  button.addEventListener('click', () => {
    const input = document.getElementById(button.dataset.togglePassword);
    if (!input) return;
    const visible = input.type === 'text';
    input.type = visible ? 'password' : 'text';
    button.setAttribute('aria-label', visible ? GrupizoI18n.t('auth.password_show') : GrupizoI18n.t('auth.password_hide'));
    button.setAttribute('aria-pressed', String(!visible));
  });
});

document.querySelectorAll('[data-profile-form]').forEach((form) => {
  const personRadios = form.querySelectorAll('[data-person-type]');
  const sections = form.querySelectorAll('[data-person-section]');
  const source = form.querySelector('[data-acquisition-source]');
  const otherField = form.querySelector('[data-acquisition-other]');

  const syncPersonType = () => {
    const selected = form.querySelector('[data-person-type]:checked')?.value || 'pf';
    sections.forEach((section) => {
      const visible = section.dataset.personSection === selected;
      section.hidden = !visible;
      section.querySelectorAll('input').forEach((input) => {
        input.disabled = !visible;
        input.required = visible;
      });
    });
  };

  const syncAcquisitionOther = () => {
    const visible = source?.value === 'other';
    if (otherField) {
      otherField.hidden = !visible;
      const input = otherField.querySelector('input');
      if (input) input.disabled = !visible;
    }
  };

  personRadios.forEach((radio) => radio.addEventListener('change', syncPersonType));
  source?.addEventListener('change', syncAcquisitionOther);
  syncPersonType();
  syncAcquisitionOther();
});

document.querySelectorAll('[data-profile-form]').forEach((form) => {
  const steps = [...form.querySelectorAll('[data-registration-step]')];
  const progress = [...form.querySelectorAll('[data-progress-step]')];
  let activeStep = 1;

  const isValidCpf = (value) => {
    const digits = value.replace(/\D/g, '');
    if (!/^\d{11}$/.test(digits) || /^(\d)\1{10}$/.test(digits)) return false;
    for (let position = 9; position < 11; position += 1) {
      let sum = 0;
      for (let index = 0; index < position; index += 1) sum += Number(digits[index]) * ((position + 1) - index);
      const remainder = sum % 11;
      if (Number(digits[position]) !== (remainder < 2 ? 0 : 11 - remainder)) return false;
    }
    return true;
  };

  const isValidCnpj = (value) => {
    const digits = value.replace(/\D/g, '');
    if (!/^\d{14}$/.test(digits) || /^(\d)\1{13}$/.test(digits)) return false;
    const weights = [[5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2], [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]];
    return weights.every((weightSet, position) => {
      const sum = weightSet.reduce((total, weight, index) => total + Number(digits[index]) * weight, 0);
      const remainder = sum % 11;
      return Number(digits[position + 12]) === (remainder < 2 ? 0 : 11 - remainder);
    });
  };

  const syncStep = () => {
    steps.forEach((step) => { step.hidden = Number(step.dataset.registrationStep) !== activeStep; });
    progress.forEach((item) => {
      const step = Number(item.dataset.progressStep);
      item.classList.toggle('is-active', step === activeStep);
      item.classList.toggle('is-complete', step < activeStep);
    });
  };

  const validateStep = (stepNumber, showErrors = true) => {
    const step = steps.find((item) => Number(item.dataset.registrationStep) === stepNumber);
    if (!step) return true;
    const documentInput = step.querySelector('[data-document-mask]:not(:disabled)');
    if (documentInput) {
      const validDocument = documentInput.dataset.documentMask === 'cpf' ? isValidCpf(documentInput.value) : isValidCnpj(documentInput.value);
      documentInput.setCustomValidity(documentInput.value !== '' && !validDocument ? GrupizoI18n.t('auth.validation.document', { type: documentInput.dataset.documentMask.toUpperCase() }) : '');
    }
    const confirmation = step.querySelector('[data-password-confirmation]');
    if (confirmation) {
      const password = form.querySelector('[name="password"]');
      confirmation.setCustomValidity(password && confirmation.value !== password.value ? GrupizoI18n.t('auth.password.errors.mismatch') : '');
    }
    const fields = [...step.querySelectorAll('input:not(:disabled), select:not(:disabled)')];
    const invalidField = fields.find((field) => !field.checkValidity());
    if (invalidField && showErrors) invalidField.reportValidity();
    return !invalidField;
  };

  form.querySelectorAll('[data-step-next]').forEach((button) => button.addEventListener('click', () => {
    if (!validateStep(activeStep)) return;
    activeStep = Math.min(activeStep + 1, steps.length);
    syncStep();
    steps[activeStep - 1]?.querySelector('input, select')?.focus();
  }));
  form.querySelectorAll('[data-step-previous]').forEach((button) => button.addEventListener('click', () => {
    activeStep = Math.max(activeStep - 1, 1);
    syncStep();
  }));
  form.addEventListener('submit', (event) => {
    const invalidStep = [1, 2, 3].find((step) => !validateStep(step, false));
    if (invalidStep) {
      event.preventDefault();
      activeStep = invalidStep;
      syncStep();
      validateStep(invalidStep, true);
    }
  });
  syncStep();
});

document.querySelectorAll('[data-password-input]').forEach((input) => {
  const meter = input.closest('form')?.querySelector('[data-password-strength]');
  const emailInput = input.closest('form')?.querySelector(`[name="${input.dataset.passwordEmail}"]`);
  if (!meter) return;

  const label = meter.querySelector('[data-strength-label]');
  const bars = meter.querySelectorAll('.strength-bars span');
  const rules = {
    length: meter.querySelector('[data-strength-rule="length"]'),
    groups: meter.querySelector('[data-strength-rule="groups"]'),
    personal: meter.querySelector('[data-strength-rule="personal"]'),
  };
  const breachStatus = meter.querySelector('[data-password-breach-status]');
  const breachLabel = meter.querySelector('[data-password-breach-label]');
  const breachUrl = meter.dataset.passwordCheckUrl;
  const breachToken = meter.dataset.passwordCheckToken;
  let lastCheckedPassword = '';

  const setBreachStatus = (status, message) => {
    if (!breachStatus || !breachLabel) return;
    breachStatus.classList.remove('is-pending', 'is-checking', 'is-safe', 'is-breached', 'is-unavailable');
    breachStatus.classList.add(`is-${status}`);
    breachLabel.textContent = message;
  };

  const getPasswordFacts = () => {
    const password = input.value;
    const normalized = password.toLowerCase();
    const emailLocal = (emailInput?.value || '').split('@')[0].toLowerCase();
    const groups = [/[a-z]/.test(password), /[A-Z]/.test(password), /\d/.test(password), /[^\p{L}\p{N}\s]/u.test(password)].filter(Boolean).length;
    const hasSequence = /(0123|1234|2345|3456|4567|5678|6789|7890|abcd|qwer)/i.test(password);
    const personal = emailLocal !== '' && normalized.includes(emailLocal);
    const localBlocked = ['password', 'password123!', 'senha123456', '123456789012', 'qwertyuiop', 'admin123456'].includes(normalized);
    return { password, groups, hasSequence, personal, localBlocked };
  };

  const updateStrength = () => {
    // Existing installer administrators authenticate; they are not choosing a new password.
    if (meter.dataset.passwordLocalOnly === 'true' && input.autocomplete === 'current-password') {
      input.setCustomValidity('');
      return;
    }
    const { password, groups, hasSequence, personal, localBlocked } = getPasswordFacts();
    let score = 0;
    if (password.length >= 8) score += 1;
    if (password.length >= 12) score += 1;
    score += Math.max(0, groups - 1);
    if (password.length < 8 || groups < 3 || hasSequence || personal || localBlocked) score = Math.min(score, 1);
    score = Math.min(4, score);

    const labels = [GrupizoI18n.t('auth.password.empty'), GrupizoI18n.t('auth.password.weak'), GrupizoI18n.t('auth.password.fair'), GrupizoI18n.t('auth.password.good'), GrupizoI18n.t('auth.password.strong')];
    meter.dataset.score = String(score);
    if (label) label.textContent = labels[score];
    bars.forEach((bar, index) => bar.classList.toggle('is-active', index < score));
    rules.length?.classList.toggle('is-passed', password.length >= 8);
    rules.groups?.classList.toggle('is-passed', groups >= 3);
    rules.personal?.classList.toggle('is-passed', password.length > 0 && !hasSequence);

    if (password !== lastCheckedPassword) {
      lastCheckedPassword = '';
      setBreachStatus('pending', GrupizoI18n.t('auth.password.unchecked'));
      if (password.length >= 8 && groups >= 3 && !hasSequence && !personal && !localBlocked) {
        input.setCustomValidity(meter.dataset.passwordLocalOnly === 'true' ? '' : GrupizoI18n.t('auth.password.confirm_check'));
      } else {
        input.setCustomValidity(password === '' ? '' : GrupizoI18n.t('auth.password.require_strong'));
      }
    }
  };

  const checkPasswordBreach = async () => {
    const { password, groups, hasSequence, personal, localBlocked } = getPasswordFacts();
    if (!breachUrl || !breachToken || password.length < 8 || password === lastCheckedPassword || groups < 3 || hasSequence || personal || localBlocked) return;

    setBreachStatus('checking', GrupizoI18n.t('auth.password.checking'));
    try {
      const response = await fetch(breachUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
        body: JSON.stringify({ password, csrf_token: breachToken }),
      });
      const result = await response.json();
      if (password !== input.value) return;
      lastCheckedPassword = password;
      if (result.status === 'safe') {
        input.setCustomValidity('');
        setBreachStatus('safe', GrupizoI18n.t('auth.password.safe'));
      } else if (result.status === 'breached') {
        input.setCustomValidity(GrupizoI18n.t('auth.password.breached_error'));
        setBreachStatus('breached', GrupizoI18n.t('auth.password.breached'));
      } else {
        input.setCustomValidity(GrupizoI18n.t('auth.password.security_unavailable'));
        setBreachStatus('unavailable', GrupizoI18n.t('auth.password.check_unavailable'));
      }
    } catch {
      if (password === input.value) {
        input.setCustomValidity(GrupizoI18n.t('auth.password.security_unavailable'));
        setBreachStatus('unavailable', GrupizoI18n.t('auth.password.check_unavailable'));
      }
    }
  };

  input.addEventListener('input', updateStrength);
  input.addEventListener('blur', checkPasswordBreach);
  emailInput?.addEventListener('input', updateStrength);
  updateStrength();
});

document.querySelectorAll('[data-password-breach-info]').forEach((button) => {
  const tooltip = document.getElementById(button.getAttribute('aria-controls'));
  if (!tooltip) return;
  button.addEventListener('click', () => {
    const expanded = button.getAttribute('aria-expanded') === 'true';
    button.setAttribute('aria-expanded', String(!expanded));
    tooltip.hidden = expanded;
  });
});

document.querySelectorAll('[data-document-mask]').forEach((input) => {
  const formatters = {
    cpf: (digits) => digits
      .replace(/^(\d{3})(\d)/, '$1.$2')
      .replace(/^(\d{3})\.(\d{3})(\d)/, '$1.$2.$3')
      .replace(/\.(\d{3})(\d)/, '.$1-$2'),
    cnpj: (digits) => digits
      .replace(/^(\d{2})(\d)/, '$1.$2')
      .replace(/^(\d{2})\.(\d{3})(\d)/, '$1.$2.$3')
      .replace(/\.(\d{3})(\d)/, '.$1/$2')
      .replace(/(\d{4})(\d)/, '$1-$2'),
  };

  input.addEventListener('input', () => {
    const maxLength = input.dataset.documentMask === 'cpf' ? 11 : 14;
    const digits = input.value.replace(/\D/g, '').slice(0, maxLength);
    input.value = formatters[input.dataset.documentMask](digits);
  });
});
