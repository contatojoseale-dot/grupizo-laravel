/* Real installer controller: no simulated connection, timers or installation results. */
(() => {
 'use strict';
 const $ = selector => document.querySelector(selector);
 const owner = $('[data-setup-owner]'), domain = $('[data-setup-domain]');
 if (!owner || !domain) return;
 const progress = $('[data-setup-progress]'), success = $('[data-setup-success]');
 const error = $('[data-setup-error]'), notice = $('[data-setup-notice]');
 const connection = $('[data-setup-connection]'), finish = $('[data-setup-finish]');
 const test = $('[data-setup-test]'), title = $('[data-setup-title]');
 const operations = [
  ['verify','Validando configurações'],['cloudflare','Validando conexão Cloudflare'],
  ['tunnel','Preparando Cloudflare Tunnel'],['dns','Configurando domínio e DNS'],
  ['config','Configurando HTTPS e aplicação'],['turnstile','Configurando proteção anti-robô'],['domains','Preparando domínios personalizados'],
  ['services','Inicializando serviços'],
  ['database','Verificando PostgreSQL e Redis'],['workers','Verificando workers e WhatsApp'],
  ['security','Verificando segurança'],['finish','Finalizando instalação']
 ];
 let state = null, busy = false, timer = null, polling = false, activeStep = null, visible = true;
 let validatedForm = null;
 const formSnapshot = () => JSON.stringify(['domain','account_id','zone_id','token'].map(k => domain.elements[k].value));
 function fail(message) { error.textContent = message; error.hidden = false; }
 function status(element, text, kind = '') {
  element.textContent = text; element.className = 'setup-status' + (kind ? ' is-' + kind : ''); element.hidden = !text;
 }
 async function api(action, body) {
  const controller = new AbortController(), timeout = setTimeout(() => controller.abort(), 30000);
  try {
   const response = await fetch('/api/setup/' + action, {
    method: body === undefined ? 'GET' : 'POST', credentials: 'same-origin', cache: 'no-store',
    headers: {'Content-Type':'application/json','X-CSRF-Token':state?.csrf || ''}, signal:controller.signal,
    ...(body === undefined ? {} : {body:JSON.stringify(body)})
   });
   let result;
   try { result = await response.json(); } catch (_) { throw new Error('Resposta indisponível. Atualize para consultar o estado salvo antes de tentar novamente.'); }
   if (!response.ok) throw new Error(result.message || 'Não foi possível concluir a operação.');
   return result;
  } catch (e) {
   if (e.name === 'AbortError' || e instanceof TypeError) throw new Error('A conexão foi interrompida. Atualize para consultar o estado salvo; a operação não será reenviada automaticamente.');
   throw e;
  } finally { clearTimeout(timeout); }
 }
 function step(n) {
  owner.hidden = n !== 1; domain.hidden = n !== 2; progress.hidden = n !== 3; success.hidden = true;
  document.querySelectorAll('[data-setup-indicator]').forEach(e => {
   const value = Number(e.dataset.setupIndicator);
   e.classList.toggle('is-active',value === n); e.classList.toggle('is-complete',value < n);
   if (value === n) e.setAttribute('aria-current','step'); else e.removeAttribute('aria-current');
  });
  title.textContent = ['Cadastrar usuário principal','Configurar domínio e Cloudflare','Instalando a Grupizo'][n-1];
  $('[data-setup-intro]').textContent = [state?.existing_admin && !state?.authenticated ? 'Entre com o administrador existente para retomar com segurança.' : 'Crie a conta que vai administrar sua instalação.','Conecte seu domínio e prepare o acesso seguro à Grupizo.','Acompanhe as verificações reais da sua instalação.'][n-1];
  if (activeStep !== n) title.focus({preventScroll:true});
  activeStep = n;
 }
 function syncFinish() { finish.disabled = busy || !state?.validated || validatedForm !== formSnapshot(); }
 function render(s) {
  state = s; status(notice,''); error.hidden = true;
  if (s.authenticated) {
   owner.elements.name.value = s.user.name; owner.elements.email.value = s.user.email;
   for (const name of ['name','email','password','confirmation']) owner.elements[name].disabled = true;
   for (const [key,value] of Object.entries(s.form)) if (domain.elements[key]) domain.elements[key].value = value;
   domain.elements.token.value = ''; domain.elements.token.type = 'password';
   domain.elements.token.required = !s.token_configured;
   domain.elements.token.placeholder = s.token_configured ? 'Token protegido já salvo; deixe vazio para manter.' : 'Cole seu token de API';
   validatedForm = s.validated ? formSnapshot() : null;
   status(connection,s.validated ? 'Conexão validada. A permissão de escrita será confirmada ao preparar os recursos.' : 'Não verificado. Preencha os campos e teste a conexão.',s.validated ? 'success' : '');
  } else if (s.existing_admin) {
   owner.elements.name.required = false; owner.elements.name.disabled = true;
   owner.elements.confirmation.required = false; owner.elements.confirmation.disabled = true;
   $('[data-setup-confirm]').hidden = true; $('[data-password-strength]').hidden = true;
   owner.elements.password.autocomplete = 'current-password'; owner.elements.password.placeholder = 'Sua senha atual';
   owner.elements.password.minLength = 1; owner.elements.password.setCustomValidity('');
  }
  syncFinish();
  if (s.status === 'complete') {
   step(3); progress.hidden = true; success.hidden = false;
   title.textContent = 'Instalação concluída'; $('[data-setup-intro]').textContent = 'Tudo pronto para acessar sua Grupizo.';
   const url = new URL(s.url);
   if (url.protocol !== 'https:' || url.username || url.password || url.hostname !== s.form.domain) { success.hidden = true; throw new Error('O endereço final não corresponde à instalação.'); }
   for (const e of [$('[data-setup-url]'),$('[data-setup-access]')]) e.href = url.href;
   $('[data-setup-url]').textContent = s.url;
   const labels = {application:'Aplicação e HTTPS',database:'PostgreSQL',redis:'Redis',workers:'Workers',whatsapp:'WhatsApp',tunnel:'Cloudflare Tunnel'};
   const list = $('[data-setup-health]'); list.replaceChildren();
   for (const [key,value] of Object.entries(s.health)) {
    const dt = document.createElement('dt'), dd = document.createElement('dd');
    dt.textContent = labels[key] || key; dd.textContent = value ? 'Operacional' : 'Pendente'; list.append(dt,dd);
   }
   clearTimeout(timer); return;
  }
  if (s.authenticated && ['running','failed'].includes(s.status)) {
   step(3);
   const done = operations.filter(([key]) => s.steps[key] === 'done').length;
   progress.querySelector('progress').value = done;
   $('[data-setup-count]').textContent = `${done} de ${operations.length} verificações concluídas. O progresso acompanha as operações, não o tempo.`;
   const current = $('[data-setup-current]');
   const message = s.events.at(-1)?.message || 'Verificando configurações';
   if (current.textContent !== message) current.textContent = message;
   current.classList.toggle('setup-busy',s.status === 'running');
   const list = $('[data-setup-operations]'); list.replaceChildren();
   for (const [key,label] of operations) {
    const row = document.createElement('li'), name = document.createElement('span'), result = document.createElement('span');
    const value = s.steps[key]; name.textContent = label;
    result.textContent = value === 'done' ? 'Concluído' : value === 'running' ? (s.status === 'failed' ? 'Interrompido' : 'Em andamento') : 'Aguardando';
    row.className = value === 'done' ? 'is-done' : value === 'running' ? 'is-running' : ''; row.append(name,result); list.append(row);
   }
   const events = $('[data-setup-events]'); events.replaceChildren();
   for (const e of s.events) { const li = document.createElement('li'); li.textContent = e.message; events.append(li); }
   $('[data-setup-retry]').hidden = s.status !== 'failed'; if (s.error) fail(s.error);
   if (s.status === 'running') schedule();
  } else step(s.authenticated ? 2 : 1);
 }
 function schedule() {
  clearTimeout(timer); if (!visible) return;
  timer = setTimeout(async () => {
   if (polling) return; polling = true;
   try { render(await api('status')); }
   catch (e) { fail(e.message); } finally { polling = false; }
  },1500);
 }
 async function run(button,action,body) {
  if (busy) return false;
  busy = true; error.hidden = true; button.classList.add('setup-busy'); button.setAttribute('aria-busy','true');
  const buttons = [...document.querySelectorAll('form button,[data-setup-retry]')];
  const locked = [...document.querySelectorAll('form input')].map(e => [e,e.readOnly]);
  buttons.forEach(e => e.disabled = true); locked.forEach(([e]) => e.readOnly = true);
  status(notice,action === 'test' ? 'Vinculando e verificando a configuração…' : 'Processando sua solicitação…');
  let ok = false;
  try { render(await api(action,body)); ok = true; }
  catch (e) {
   fail(e.message); status(notice,'');
   if (action === 'test') { if (state) state.validated = false; validatedForm = null; status(connection,'Não foi possível validar a conexão. Confira os dados e tente novamente.','error'); }
  } finally {
   busy = false; buttons.forEach(e => e.disabled = false); locked.forEach(([e,value]) => e.readOnly = value);
   button.classList.remove('setup-busy'); button.removeAttribute('aria-busy'); syncFinish();
  }
  return ok;
 }
 const confirmationError = $('#setup-confirmation-error');
 owner.elements.confirmation.addEventListener('input',() => { confirmationError.hidden = true; owner.elements.confirmation.removeAttribute('aria-invalid'); });
 owner.addEventListener('submit',e => {
  e.preventDefault(); if (state?.authenticated) { step(2); return; }
  if (!state || busy) return;
  const data = Object.fromEntries(new FormData(owner));
  if (!state.existing_admin && data.password !== data.confirmation) {
   confirmationError.textContent = 'As senhas não coincidem.'; confirmationError.hidden = false;
   owner.elements.confirmation.setAttribute('aria-invalid','true'); owner.elements.confirmation.focus(); return;
  }
  run(owner.querySelector('[type=submit]'),'owner',data).then(ok => {
   if (ok) { owner.elements.password.value = ''; owner.elements.confirmation.value = ''; }
  });
 });
 $('[data-setup-back]').addEventListener('click',() => { if (!busy) { step(1); status(notice,'Usuário principal já salvo. Continue sem criar outra conta.'); } });
 function invalidate() {
  if (state) state.validated = false;
  validatedForm = null; syncFinish(); status(connection,'Não verificado. Teste novamente após alterar a configuração.');
 }
 domain.addEventListener('input',invalidate); domain.addEventListener('change',invalidate);
 test.addEventListener('click',() => {
  if (busy || !domain.reportValidity()) return;
  status(connection,'Verificando conexão com a Cloudflare…');
  run(test,'test',Object.fromEntries(new FormData(domain)));
 });
 domain.addEventListener('submit',e => {
  e.preventDefault(); syncFinish(); if (finish.disabled || !domain.reportValidity()) return;
  run(finish,'start',{configuration_id:state.configuration_id});
 });
 $('[data-setup-retry]').addEventListener('click',() => run($('[data-setup-retry]'),'start',{configuration_id:state?.configuration_id}));
 window.addEventListener('pagehide',() => { visible = false; clearTimeout(timer); });
 window.addEventListener('pageshow',() => { visible = true; if (state?.status === 'running') schedule(); });
 const token = new URLSearchParams(location.hash.slice(1)).get('setup'); history.replaceState(null,'',location.pathname);
 (async () => { try { render(await (token ? api('session',{token}) : api('status'))); } catch (e) { status(notice,''); fail(e.message + ' Use o link completo exibido no terminal para iniciar.'); } })();
})();
