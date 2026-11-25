import { OutputPanel } from './output-panel.js?v=2';

const statusLabels = { queued: GrupizoI18n.t('automations.editor.ui.na_fila'), running: GrupizoI18n.t('automations.editor.execution.running'), waiting: GrupizoI18n.t('automations.editor.execution.waiting'), success: GrupizoI18n.t('automations.editor.execution.success'), error: GrupizoI18n.t('automations.editor.execution.error'), cancelled: GrupizoI18n.t('automations.editor.js.cancelada') };
const modeLabels = { manual: GrupizoI18n.t('automations.editor.ui.manual'), node_test: GrupizoI18n.t('automations.editor.execution.node_test'), webhook_test: GrupizoI18n.t('automations.editor.execution.webhook_test'), production: GrupizoI18n.t('automations.editor.execution.production'), retry: GrupizoI18n.t('automations.editor.execution.retry') };
const element = (tag, className = '', text = '') => { const node = document.createElement(tag); if (className) node.className = className; if (text) node.textContent = text; return node; };
const formatDuration = (durationMs) => { if (!Number.isFinite(Number(durationMs))) return '—'; const value = Number(durationMs); return value < 1000 ? `${Math.round(value)} ms` : `${(value / 1000).toLocaleString('pt-BR', { maximumFractionDigits: 2 })} s`; };

export function initExecutionHistory(meta, callbacks = {}) {
  const drawer = document.querySelector('[data-execution-detail]');
  const content = drawer?.querySelector('[data-execution-detail-content]');
  const title = drawer?.querySelector('[data-execution-detail-title]');
  const summary = drawer?.querySelector('[data-execution-detail-summary]');
  const retryActions = drawer?.querySelector('[data-execution-retry-actions]');
  let requestSerial = 0; let currentExecutionId = 0; let currentResult = null; let currentNodeId = null;

  const close = () => { if (drawer) drawer.hidden = true; currentNodeId = null; requestSerial += 1; };
  drawer?.querySelector('[data-execution-detail-close]')?.addEventListener('click', close);
  const jsonBlock = (label, value, open = false) => { const details = element('details', 'graph-execution-json'); details.open = open; details.append(element('summary', '', label)); const pre = element('pre'); pre.textContent = JSON.stringify(value ?? {}, null, 2); details.append(pre); return details; };

  const load = async (executionId) => {
    const response = await fetch(`/api/automation-execution.php?automation_id=${encodeURIComponent(meta.automationId)}&execution_id=${encodeURIComponent(executionId)}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
    const result = await response.json(); if (!response.ok || result.ok !== true) throw new Error(result.error || GrupizoI18n.t('automations.editor.js.falha_ao_carregar_a_execucao'));
    currentExecutionId = Number(executionId); currentResult = result; return result;
  };

  const prepareDrawer = (result) => {
    const execution = result.execution || {}; drawer.hidden = false;
    title.textContent = execution.public_id || GrupizoI18n.t('automations.editor.dynamic.execution_number', { id: execution.id });
    summary.textContent = `${statusLabels[execution.status] || execution.status} · ${modeLabels[execution.execution_mode] || GrupizoI18n.t('automations.editor.execution.production')} · ${formatDuration(execution.duration_ms)}`;
    content.replaceChildren(); if (retryActions) retryActions.hidden = execution.status !== 'error';
  };

  const renderRun = (result, nodeId, selectedIndex = 0) => {
    prepareDrawer(result); currentNodeId = nodeId;
    const workflowNode = result.workflow?.nodes?.find((node) => node.id === nodeId);
    const runs = (result.steps || []).filter((step) => step.node_id === nodeId).sort((a, b) => (a.run_index - b.run_index) || (a.attempt - b.attempt));
    title.textContent = workflowNode?.name || runs[0]?.node_name || GrupizoI18n.t('automations.editor.ui.node');
    if (!runs.length) { summary.textContent = GrupizoI18n.t('automations.editor.js.este_node_ainda_nao_executou'); content.append(element('div', 'graph-execution-empty', GrupizoI18n.t('automations.editor.js.status_pendente_nenhum_input_ou_output_foi_registrado'))); return; }
    const index = Math.max(0, Math.min(selectedIndex, runs.length - 1)); const run = runs[index];
    summary.textContent = GrupizoI18n.t('automations.editor.dynamic.run_summary', { status: statusLabels[run.status] || run.status, run: index + 1, total: runs.length, attempt: run.attempt, duration: formatDuration(run.duration_ms) });
    if (runs.length > 1) {
      const navigation = element('nav', 'graph-node-run-navigation'); const previous = element('button', '', GrupizoI18n.t('automations.editor.js.anterior')); previous.type = 'button'; previous.disabled = index === 0;
      const label = element('strong', '', GrupizoI18n.t('automations.editor.dynamic.of', { current: index + 1, total: runs.length })); const next = element('button', '', GrupizoI18n.t('automations.editor.js.proximo')); next.type = 'button'; next.disabled = index === runs.length - 1;
      previous.addEventListener('click', () => renderRun(result, nodeId, index - 1)); next.addEventListener('click', () => renderRun(result, nodeId, index + 1)); navigation.append(previous, label, next); content.append(navigation);
    }
    const metrics = element('div', 'graph-node-run-metrics');
    [[GrupizoI18n.t('automations.editor.js.entrada'), run.input_items_count], [GrupizoI18n.t('automations.editor.js.saida'), run.output_items_count], [GrupizoI18n.t('automations.editor.js.filtrados'), run.filtered_items_count], [GrupizoI18n.t('automations.editor.js.duracao'), formatDuration(run.duration_ms)]].forEach(([label, value]) => { const item = element('span'); item.append(element('small', '', String(label)), element('strong', '', String(value ?? 0))); metrics.append(item); });
    content.append(metrics); if (run.branch) content.append(element('p', 'graph-execution-branch', GrupizoI18n.t('automations.editor.dynamic.route_used', { route: run.branch }))); if (run.error) content.append(element('p', 'graph-execution-error', run.error));
    content.append(jsonBlock(GrupizoI18n.t('automations.editor.js.input_real'), run.input_items || run.input, true)); content.append(jsonBlock(GrupizoI18n.t('automations.editor.js.parametros_historicos_somente_leitura'), run.resolved_parameters || run.parameters));
    const variables = element('section', 'graph-execution-variables'); variables.append(element('h3', '', GrupizoI18n.t('automations.editor.js.output_real')));
    const outputItems = Array.isArray(run.output_items) ? run.output_items : [{ json: run.output ?? {} }]; variables.append(new OutputPanel({ nodeId: run.node_id, nodeName: run.node_name, items: outputItems }).render()); content.append(variables);
    if (run.error_details) content.append(jsonBlock(GrupizoI18n.t('automations.editor.ui.detalhes_do_erro'), run.error_details));
  };

  const renderSummary = (result) => {
    prepareDrawer(result); currentNodeId = null; const execution = result.execution || {}; const steps = Array.isArray(result.steps) ? result.steps : [];
    if (result.trigger_payload && typeof result.trigger_payload === 'object') content.append(jsonBlock(GrupizoI18n.t('automations.editor.js.dados_do_gatilho'), result.trigger_payload));
    if (!steps.length) content.append(element('div', 'graph-execution-empty', ['queued', 'running'].includes(execution.status) ? GrupizoI18n.t('automations.editor.js.a_execucao_esta_sendo_processada') : GrupizoI18n.t('automations.editor.js.nenhum_node_gerou_log_nesta_execucao')));
    const groups = new Map(); steps.forEach((step) => { const rows = groups.get(step.node_id) || []; rows.push(step); groups.set(step.node_id, rows); });
    groups.forEach((runs, nodeId) => { const last = runs[runs.length - 1]; const button = element('button', `graph-execution-step is-${last.status}`); button.type = 'button'; const copy = element('span'); copy.append(element('strong', '', last.node_name), element('small', '', GrupizoI18n.t(runs.length === 1 ? 'automations.editor.execution.run_count_one' : 'automations.editor.execution.run_count_other', { status: statusLabels[last.status] || last.status, count: runs.length, duration: formatDuration(last.duration_ms) }))); button.append(element('i', '', last.status === 'success' ? '✓' : last.status === 'error' ? '×' : last.status === 'waiting' ? '◷' : last.status === 'skipped' ? '—' : '◦'), copy); button.addEventListener('click', () => renderRun(result, nodeId, 0)); content.append(button); });
  };

  const openDetails = async (executionId) => {
    if (!drawer || !content) return null; const serial = ++requestSerial; drawer.hidden = false; title.textContent = GrupizoI18n.t('automations.editor.dynamic.execution_number', { id: executionId }); summary.textContent = GrupizoI18n.t('automations.editor.ui.carregando_dados'); content.replaceChildren(element('div', 'graph-execution-empty', GrupizoI18n.t('automations.editor.js.consultando_logs')));
    try { const result = await load(executionId); if (serial === requestSerial) renderSummary(result); return result; } catch (error) { if (serial === requestSerial) { summary.textContent = GrupizoI18n.t('automations.editor.js.falha_ao_carregar'); content.replaceChildren(element('div', 'graph-execution-empty is-error', error.message)); } return null; }
  };
  const openNode = async (nodeId, result = currentResult) => { try { const fresh = result || await load(currentExecutionId); renderRun(fresh, nodeId, 0); } catch (error) { window.GrupizoToast.show('error', error.message); } };

  document.querySelectorAll('[data-run-open]').forEach((button) => button.addEventListener('click', () => { const executionId = Number(button.dataset.executionId); if (typeof callbacks.openViewer === 'function') callbacks.openViewer(executionId); else openDetails(executionId); }));
  retryActions?.querySelectorAll('[data-execution-retry]').forEach((button) => button.addEventListener('click', async () => {
    if (!currentExecutionId) return; button.disabled = true;
    try { const response = await fetch('/api/automation-execution-retry.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ automation_id: meta.automationId, execution_id: currentExecutionId, strategy: button.dataset.executionRetry, csrf_token: meta.csrfToken }) }); const result = await response.json(); if (!response.ok || result.ok !== true) throw new Error(result.error || GrupizoI18n.t('automations.editor.js.nao_foi_possivel_reexecutar')); close(); callbacks.openViewer?.(Number(result.execution_id)); }
    catch (error) { window.GrupizoToast.show('error', error instanceof Error ? error.message : GrupizoI18n.t('automations.editor.js.nao_foi_possivel_reexecutar')); } finally { button.disabled = false; }
  }));
  const update = (result) => { currentResult = result; if (!drawer?.hidden) { if (currentNodeId) renderRun(result, currentNodeId, 0); else renderSummary(result); } };
  return { load, open: (executionId) => callbacks.openViewer?.(Number(executionId)) ?? openDetails(executionId), openDetails, openNode, renderSummary, update, close, current: () => currentResult };
}
