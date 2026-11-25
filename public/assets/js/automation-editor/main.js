import { WorkflowState } from './state.js?v=15';
import { GraphCanvas } from './canvas.js?v=22';
import { NodePicker } from './node-picker.js?v=10';
import { NodeInspector } from './inspector.js?v=23';
import { initExecutionHistory } from './execution-history.js?v=5';
import { ExecutionStream } from './execution-stream.js?v=1';

const readJson = (id, fallback) => { try { return JSON.parse(document.getElementById(id)?.textContent || ''); } catch { return fallback; } };
const initial = readJson('automation-workflow-data', { schemaVersion: 1, nodes: [], edges: [] });
const catalog = readJson('automation-catalog-data', {});
const accounts = readJson('automation-accounts-data', []);
const googleConnections = readJson('automation-google-connections-data', []);
const tags = readJson('automation-tags-data', []);
const groups = readJson('automation-groups-data', []);
const communities = readJson('automation-communities-data', []);
const campaigns = readJson('automation-campaigns-data', []);
const meta = readJson('automation-meta-data', {});
const nodeLogs = readJson('automation-node-logs-data', []);
const form = document.querySelector('[data-automation-editor-form]');
const graphRoot = document.querySelector('[data-graph-canvas]');
if (!(form instanceof HTMLFormElement) || !(graphRoot instanceof HTMLElement)) throw new Error('Automation editor markup is incomplete.');

const hidden = form.querySelector('[data-workflow-json]');
const nameInput = form.querySelector('[name="name"]');
const descriptionInput = form.querySelector('[name="description"]');
const saveState = document.querySelector('[data-save-state]');
const state = new WorkflowState(initial, catalog);
let executionHistory = null;
const viewer = { active: false, executionId: 0, result: null, editorSnapshot: null, refreshTimer: null };
const liveRun = { active: false, executionId: 0, result: null, refreshTimer: null };
const picker = new NodePicker(document.querySelector('[data-node-picker]'), catalog, (type, context) => {
  const node = state.addNode(type, context.position, context.connection); if (node) inspector.open(node.id);
});
const inspector = new NodeInspector(document.querySelector('[data-node-inspector]'), state, catalog, { accounts, googleConnections, tags, groups, communities, campaigns, meta, nodeLogs, runNode: executeNodeToHere });
const graph = new GraphCanvas(graphRoot, state, catalog, {
  openPicker: (context) => picker.open(context),
  openInspector: (nodeId) => inspector.open(nodeId),
  openExecutionNode: (nodeId) => executionHistory?.openNode(nodeId, viewer.result),
  runNode: (nodeId) => runNodeFromCanvas(nodeId),
  togglePin: (nodeId) => toggleNodePin(nodeId),
  toggleNode: (nodeId) => toggleCanvasNode(nodeId),
  deleteNode: (nodeId) => deleteCanvasNode(nodeId)
});
const viewerExecutionStream = new ExecutionStream(meta, handleViewerExecutionEvent);
const liveExecutionStream = new ExecutionStream(meta, handleLiveExecutionEvent);

const sync = () => { hidden.value = state.serialize(); };
let autosaveTimer = null; let saving = false; let pendingAfterSave = false;
const scheduleAutosave = (reason = 'change') => {
  if (viewer.active || ['selection', 'position', 'execution-view', 'editor-restore'].includes(reason)) return;
  sync(); clearTimeout(autosaveTimer); if (saveState) { saveState.textContent = GrupizoI18n.t('automations.editor.js.alterado'); saveState.className = 'graph-save-state'; }
  autosaveTimer = setTimeout(saveDraft, 1100);
};

async function saveDraft() {
  if (saving) { pendingAfterSave = true; return false; }
  saving = true; pendingAfterSave = false; if (saveState) { saveState.textContent = GrupizoI18n.t('automations.editor.js.salvando'); saveState.className = 'graph-save-state is-saving'; } sync();
  try {
    const response = await fetch('/api/automation-draft.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' }, body: JSON.stringify({ automation_id: meta.automationId, name: nameInput.value, description: descriptionInput.value, workflow_json: hidden.value, csrf_token: meta.csrfToken }) });
    const result = await response.json(); if (!response.ok || result.ok !== true) throw new Error(result.error || GrupizoI18n.t('automations.editor.js.falha_ao_salvar'));
    if (saveState) { saveState.textContent = GrupizoI18n.t('automations.editor.ui.salvo'); saveState.className = 'graph-save-state is-saved'; saveState.removeAttribute('title'); }
    return true;
  } catch (error) { if (saveState) { saveState.textContent = GrupizoI18n.t('automations.editor.js.nao_salvo'); saveState.className = 'graph-save-state is-error'; saveState.title = error.message; } return false; }
  finally { saving = false; if (pendingAfterSave) scheduleAutosave('pending'); }
}

async function executeNodeToHere(nodeId) {
  clearTimeout(autosaveTimer); sync();
  while (saving) await new Promise((resolve) => setTimeout(resolve, 40));
  if (!await saveDraft()) throw new Error(GrupizoI18n.t('automations.editor.js.salve_o_rascunho_antes_de_executar_este_node'));
  inspector.setNodeLogs([], false); graph.clearExecutionState();
  const response = await fetch('/api/automation-node-run.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ automation_id: meta.automationId, node_id: nodeId, csrf_token: meta.csrfToken }) });
  const result = await response.json(); if (!response.ok || result.ok !== true) throw new Error(result.error || GrupizoI18n.t('automations.editor.js.nao_foi_possivel_executar_este_node'));
  const completed = await waitForNodeExecution(result.execution_id, nodeId);
  return completed;
}

async function waitForNodeExecution(executionId, nodeId) {
  for (let attempt = 0; attempt < 600; attempt++) {
    const response = await fetch(`/api/automation-execution.php?automation_id=${encodeURIComponent(meta.automationId)}&execution_id=${encodeURIComponent(executionId)}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
    const result = await response.json(); if (!response.ok || result.ok !== true) throw new Error(result.error || GrupizoI18n.t('automations.editor.js.nao_foi_possivel_consultar_o_teste'));
    if (['queued', 'running', 'waiting'].includes(result.execution?.status)) { await new Promise((resolve) => setTimeout(resolve, 500)); continue; }
    const logs = executionStepsToLogs(result.steps || []);
    const log = [...logs].reverse().find((item) => item.node_id === nodeId) || logs.at(-1) || null;
    if (result.execution?.status !== 'success' || log?.status === 'failed') {
      const error = new Error(log?.error_summary || result.execution?.error_summary || GrupizoI18n.t('automations.editor.js.a_etapa_nao_foi_concluida')); error.details = stepDetails(log); throw error;
    }
    return { executionId, log, logs, steps: result.steps || [], execution: result.execution || null };
  }
  throw new Error(GrupizoI18n.t('automations.editor.js.o_teste_continua_em_processamento_consulte_o_historico_de_ex'));
}

const stepDetails = (log) => {
  try { return JSON.parse(log?.error_details_json || 'null'); } catch { return null; }
};

const executionStepsToLogs = (steps = []) => steps.map((step) => ({
  node_id: step.node_id, node_type: step.node_type, status: step.status === 'success' ? 'succeeded' : step.status === 'error' ? 'failed' : step.status, attempt: step.attempt,
  branch: step.branch ?? null, input_items_count: Number(step.input_items_count || 0), output_items_count: Number(step.output_items_count || 0),
  input_json: JSON.stringify(step.input ?? {}), output_json: JSON.stringify(step.output ?? {}),
  input_items_json: JSON.stringify(step.input_items ?? []), output_items_json: JSON.stringify(step.output_items ?? []),
  parameters_json: JSON.stringify(step.parameters ?? {}), resolved_parameters_json: JSON.stringify(step.resolved_parameters ?? {}),
  error_summary: step.error || null, error_details_json: JSON.stringify(step.error_details ?? null),
  started_at: step.started_at, finished_at: step.finished_at,
}));

function outputItemsFromLog(log) {
  if (!log) return [];
  try { const items = JSON.parse(log.output_items_json || 'null'); if (Array.isArray(items)) return items; } catch {}
  try { const output = JSON.parse(log.output_json || 'null'); return output && typeof output === 'object' ? [{ json: output }] : []; } catch { return []; }
}

function outputFromLog(log) {
  try { const output = JSON.parse(log?.output_json || 'null'); return output && typeof output === 'object' ? output : null; } catch { return null; }
}

async function runNodeFromCanvas(nodeId) {
  if (liveRun.active) { window.GrupizoToast.show('warning', GrupizoI18n.t('automations.editor.js.pare_a_execucao_atual_antes_de_testar_um_node_isoladamente')); return null; }
  const node = state.getNode(nodeId);
  const externalActionTypes = new Set(['whatsapp.send', 'whatsapp.send_group', 'whatsapp.send_community', 'webhook.send', 'http.request', 'google.sheets_add_row', 'google.calendar_create_event']);
  if (node && externalActionTypes.has(node.type) && !window.confirm(GrupizoI18n.t('automations.editor.js.este_teste_pode_executar_uma_acao_externa_real_deseja_contin'))) return null;
  try {
    const result = await executeNodeToHere(nodeId);
    inspector.setNodeLogs(result.logs || []); graph.setExecutionState(result.steps || []);
    return result;
  } catch (error) {
    console.error('[automation-editor] Falha ao executar node:', error);
    window.GrupizoToast.show('error', error instanceof Error ? error.message : GrupizoI18n.t('automations.editor.js.nao_foi_possivel_executar_este_node'));
    return null;
  }
}

async function toggleNodePin(nodeId) {
  const node = state.getNode(nodeId); if (!node) return;
  const config = structuredClone(node.config || {});
  if (config._pinned_output && typeof config._pinned_output === 'object') {
    state.setPinnedOutput(nodeId, null); inspector.renderLog?.(nodeId); return;
  }
  const log = [...inspector.nodeLogs].reverse().find((item) => item.node_id === nodeId && item.status === 'succeeded');
  const output = outputFromLog(log); const items = outputItemsFromLog(log);
  if (!output || items.length === 0) {
    window.GrupizoToast.show('warning', GrupizoI18n.t('automations.editor.js.execute_este_node_com_sucesso_antes_de_fixar_os_dados')); return;
  }
  state.setPinnedOutput(nodeId, { _pinned_output: output, _pinned_output_items: items, _pinned_branch: log?.branch || 'default' });
  if (inspector.nodeId) inspector.renderLog?.(inspector.nodeId);
}

function toggleCanvasNode(nodeId) {
  const node = state.getNode(nodeId); if (!node) return;
  state.updateNode(nodeId, { disabled: !node.disabled });
}

function deleteCanvasNode(nodeId) {
  const node = state.getNode(nodeId); if (!node || state.isTrigger(node)) return;
  state.selectNode(nodeId); state.removeSelected();
}

state.subscribe((reason) => scheduleAutosave(reason)); nameInput?.addEventListener('input', () => scheduleAutosave('name')); descriptionInput?.addEventListener('input', () => scheduleAutosave('description'));
form.addEventListener('submit', () => { clearTimeout(autosaveTimer); sync(); }); sync();

document.querySelector('[data-add-node-main]')?.addEventListener('click', () => {
  const rect = graphRoot.getBoundingClientRect(); picker.open({ position: graph.screenToWorld(rect.left + rect.width / 2, rect.top + rect.height / 2), connection: null });
});

document.querySelector('[data-undo]')?.addEventListener('click', () => state.undo());
document.querySelector('[data-redo]')?.addEventListener('click', () => state.redo());

const activateEditorTab = (tab) => {
  if (viewer.active) leaveExecutionViewer();
  document.querySelectorAll('[data-editor-tab]').forEach((item) => item.classList.toggle('is-active', item.dataset.editorTab === tab));
  document.querySelector('[data-editor-view]').hidden = tab !== 'editor'; document.querySelector('[data-executions-view]').hidden = tab !== 'executions';
  if (tab === 'editor') requestAnimationFrame(() => graph.fit());
};
document.querySelectorAll('[data-editor-tab]').forEach((button) => button.addEventListener('click', () => activateEditorTab(button.dataset.editorTab)));
executionHistory = initExecutionHistory(meta, { openViewer: openExecutionViewer });
const requestedView = new URLSearchParams(window.location.search);
if (requestedView.get('tab') === 'executions') activateEditorTab('executions');
const requestedExecution = Number(requestedView.get('execution') || 0);
if (requestedExecution > 0) executionHistory.open(requestedExecution);

const viewerBar = document.querySelector('[data-execution-viewer-bar]');
const viewerTitle = viewerBar?.querySelector('[data-execution-viewer-title]');
const viewerMeta = viewerBar?.querySelector('[data-execution-viewer-meta]');
const viewerStatus = viewerBar?.querySelector('[data-execution-viewer-status]');
const viewerTime = viewerBar?.querySelector('[data-execution-viewer-time]');
const viewerCancel = viewerBar?.querySelector('[data-execution-viewer-cancel]');
const viewerCopy = viewerBar?.querySelector('[data-execution-copy-editor]');
const executeWorkflowButton = document.querySelector('[data-execute-workflow]');
const stopWorkflowButton = document.querySelector('[data-stop-workflow]');
const awaitingTrigger = document.querySelector('[data-awaiting-trigger]');
const finalStatuses = new Set(['success', 'error', 'cancelled']);
const statusLabels = { queued: GrupizoI18n.t('automations.editor.ui.na_fila'), running: GrupizoI18n.t('automations.editor.execution.running'), waiting: GrupizoI18n.t('automations.editor.execution.waiting'), success: GrupizoI18n.t('automations.editor.execution.success'), error: GrupizoI18n.t('automations.editor.execution.error'), cancelled: GrupizoI18n.t('automations.editor.js.cancelada') };
const modeLabels = { manual: GrupizoI18n.t('automations.editor.ui.manual'), production: GrupizoI18n.t('automations.editor.execution.production'), node_test: GrupizoI18n.t('automations.editor.execution.node_test'), webhook_test: GrupizoI18n.t('automations.editor.execution.webhook_test'), retry: GrupizoI18n.t('automations.editor.execution.retry') };

function renderViewerHeader(result) {
  const execution = result?.execution || {};
  if (viewerTitle) viewerTitle.textContent = execution.public_id || GrupizoI18n.t('automations.editor.dynamic.execution_number', { id: execution.id || viewer.executionId });
  if (viewerMeta) viewerMeta.textContent = GrupizoI18n.t('automations.editor.dynamic.started_at', { mode: modeLabels[execution.execution_mode] || GrupizoI18n.t('automations.editor.execution.production'), date: formatTimestamp(execution.started_at || execution.created_at) });
  if (viewerStatus) { viewerStatus.textContent = statusLabels[execution.status] || execution.status || GrupizoI18n.t('automations.editor.ui.na_fila'); viewerStatus.className = `graph-execution-viewer-status is-${execution.status || 'queued'}`; }
  if (viewerTime) viewerTime.textContent = execution.status === 'waiting' && execution.resume_at ? GrupizoI18n.t('automations.editor.dynamic.resume_at', { date: formatTimestamp(execution.resume_at) }) : formatDuration(execution.duration_ms);
  if (viewerCancel) viewerCancel.hidden = !['queued', 'running', 'waiting'].includes(execution.status);
}

async function openExecutionViewer(executionId) {
  try {
    const result = await executionHistory.load(executionId);
    if (!viewer.active) viewer.editorSnapshot = state.serialize();
    viewer.active = true; viewer.executionId = Number(executionId); viewer.result = result;
    document.body.classList.add('is-execution-viewer'); setEditorReadOnly(true); if (viewerBar) viewerBar.hidden = false;
    document.querySelectorAll('[data-editor-tab]').forEach((item) => item.classList.toggle('is-active', item.dataset.editorTab === 'executions'));
    document.querySelector('[data-editor-view]').hidden = false; document.querySelector('[data-executions-view]').hidden = true;
    inspector.close?.(); picker.close?.(); executionHistory.close();
    state.restore(JSON.stringify(result.workflow), 'execution-view'); graph.setReadOnly(true); graph.setExecutionState(result.steps || []); renderViewerHeader(result);
    requestAnimationFrame(() => graph.fit());
    if (!finalStatuses.has(result.execution?.status)) viewerExecutionStream.start(executionId); else viewerExecutionStream.stop();
    const url = new URL(window.location.href); url.searchParams.set('tab', 'executions'); url.searchParams.set('execution', String(executionId)); history.replaceState({}, '', url);
  } catch (error) { window.GrupizoToast.show('error', error instanceof Error ? error.message : GrupizoI18n.t('automations.editor.js.nao_foi_possivel_abrir_esta_execucao')); }
}

function leaveExecutionViewer(options = {}) {
  if (!viewer.active) return; viewerExecutionStream.stop(); clearTimeout(viewer.refreshTimer); executionHistory?.close(); graph.setReadOnly(false);
  if (options.clearExecution !== false) graph.clearExecutionState();
  const snapshot = viewer.editorSnapshot; viewer.active = false; viewer.executionId = 0; viewer.result = null; viewer.editorSnapshot = null;
  document.body.classList.remove('is-execution-viewer'); setEditorReadOnly(false); if (viewerBar) viewerBar.hidden = true;
  if (options.restore !== false && snapshot) state.restore(snapshot, 'editor-restore');
  if (options.restore !== false && liveRun.result) {
    inspector.setNodeLogs(executionStepsToLogs(liveRun.result.steps || []));
    graph.setExecutionState(liveRun.result.steps || []);
  }
  const url = new URL(window.location.href); url.searchParams.delete('execution'); history.replaceState({}, '', url);
}

function handleViewerExecutionEvent(event) {
  if (!viewer.active || String(event.executionId || '') !== String(viewer.result?.execution?.public_id || '')) return;
  graph.applyExecutionEvent(event);
  const status = event.type === 'execution.finished' ? 'success' : event.type === 'execution.failed' ? 'error' : event.type === 'execution.cancelled' ? 'cancelled' : event.type === 'execution.waiting' ? 'waiting' : ['execution.started', 'execution.resumed'].includes(event.type) ? 'running' : null;
  if (status) { viewer.result.execution.status = status; if (event.durationMs != null) viewer.result.execution.duration_ms = event.durationMs; if (event.resumeAt) viewer.result.execution.resume_at = event.resumeAt; renderViewerHeader(viewer.result); }
  clearTimeout(viewer.refreshTimer); viewer.refreshTimer = setTimeout(async () => {
    if (!viewer.active) return;
    try { const fresh = await executionHistory.load(viewer.executionId); viewer.result = fresh; executionHistory.update(fresh); graph.setExecutionState(fresh.steps || []); renderViewerHeader(fresh); if (finalStatuses.has(fresh.execution?.status)) viewerExecutionStream.stop(); } catch {}
  }, finalStatuses.has(status) ? 50 : 180);
}

function setWorkflowRunControls(running) {
  if (executeWorkflowButton) { executeWorkflowButton.hidden = running; executeWorkflowButton.disabled = false; }
  if (stopWorkflowButton) { stopWorkflowButton.hidden = !running; stopWorkflowButton.disabled = false; }
}

function applyLiveExecutionResult(result) {
  liveRun.result = result; executionHistory.update?.(result);
  if (awaitingTrigger) awaitingTrigger.hidden = !(result?.execution?.status === 'waiting' && result.execution.event_id == null);
  const steps = result?.steps || [];
  graph.setExecutionState(steps); inspector.setNodeLogs(executionStepsToLogs(steps));
}

function finishLiveExecution(result = null) {
  if (result) applyLiveExecutionResult(result);
  liveExecutionStream.stop(); clearTimeout(liveRun.refreshTimer);
  liveRun.active = false; liveRun.executionId = 0; setWorkflowRunControls(false);
  if (awaitingTrigger) awaitingTrigger.hidden = true;
}

async function refreshLiveExecution() {
  if (!liveRun.active || !liveRun.executionId) return;
  const executionId = liveRun.executionId;
  const fresh = await executionHistory.load(executionId);
  if (!liveRun.active || liveRun.executionId !== executionId) return;
  applyLiveExecutionResult(fresh);
  if (finalStatuses.has(fresh.execution?.status)) finishLiveExecution();
}

async function startLiveExecution(executionId) {
  liveExecutionStream.stop(); clearTimeout(liveRun.refreshTimer); graph.clearExecutionState(); inspector.setNodeLogs([], false);
  liveRun.active = true; liveRun.executionId = Number(executionId); liveRun.result = null; setWorkflowRunControls(true);
  try {
    const result = await executionHistory.load(executionId);
    if (!liveRun.active || liveRun.executionId !== Number(executionId)) return;
    applyLiveExecutionResult(result);
    if (finalStatuses.has(result.execution?.status)) finishLiveExecution(); else liveExecutionStream.start(executionId);
  } catch (error) {
    finishLiveExecution(); throw error;
  }
}

function handleLiveExecutionEvent(event) {
  if (!liveRun.active || String(event.executionId || '') !== String(liveRun.result?.execution?.public_id || '')) return;
  graph.applyExecutionEvent(event);
  const status = event.type === 'execution.finished' ? 'success' : event.type === 'execution.failed' ? 'error' : event.type === 'execution.cancelled' ? 'cancelled' : event.type === 'execution.waiting' ? 'waiting' : ['execution.started', 'execution.resumed'].includes(event.type) ? 'running' : null;
  if (status && liveRun.result?.execution) liveRun.result.execution.status = status;
  clearTimeout(liveRun.refreshTimer);
  liveRun.refreshTimer = setTimeout(() => refreshLiveExecution().catch(() => {}), finalStatuses.has(status) ? 40 : 170);
}

document.querySelector('[data-execution-viewer-back]')?.addEventListener('click', () => {
  leaveExecutionViewer();
  const url = new URL(window.location.href); url.searchParams.set('tab', 'executions'); url.searchParams.delete('execution'); window.location.assign(url.toString());
});
viewerCopy?.addEventListener('click', () => {
  if (!viewer.active || !viewer.result?.workflow) return;
  const copied = viewer.result;
  leaveExecutionViewer({ restore: false, clearExecution: false });
  state.restore(JSON.stringify(copied.workflow), 'execution-copy');
  inspector.setNodeLogs(executionStepsToLogs(copied.steps || [])); graph.setExecutionState(copied.steps || []);
  activateEditorTab('editor');
  const url = new URL(window.location.href); url.searchParams.delete('tab'); url.searchParams.delete('execution'); history.replaceState({}, '', url);
});
viewerCancel?.addEventListener('click', async () => {
  if (!viewer.active) return; viewerCancel.disabled = true;
  try { const response = await fetch('/api/automation-execution-cancel.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ automation_id: meta.automationId, execution_id: viewer.executionId, csrf_token: meta.csrfToken }) }); const result = await response.json(); if (!response.ok || result.ok !== true) throw new Error(result.error || GrupizoI18n.t('automations.editor.js.nao_foi_possivel_cancelar')); }
  catch (error) { window.GrupizoToast.show('error', error.message); } finally { viewerCancel.disabled = false; }
});

executeWorkflowButton?.addEventListener('click', async (event) => {
  const button = event.currentTarget; button.disabled = true;
  try {
    clearTimeout(autosaveTimer); sync(); while (saving) await new Promise((resolve) => setTimeout(resolve, 40));
    if (!await saveDraft()) throw new Error(GrupizoI18n.t('automations.editor.js.salve_o_rascunho_antes_de_executar_o_workflow'));
    const response = await fetch('/api/automation-execution-start.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ automation_id: meta.automationId, csrf_token: meta.csrfToken }) });
    const result = await response.json(); if (!response.ok || result.ok !== true) throw new Error(result.error || GrupizoI18n.t('automations.editor.js.nao_foi_possivel_iniciar_o_workflow'));
    await startLiveExecution(Number(result.execution_id));
  } catch (error) { console.error('[automation-editor] Falha ao iniciar execução no editor:', error); window.GrupizoToast.show('error', error instanceof Error ? error.message : GrupizoI18n.t('automations.editor.js.nao_foi_possivel_iniciar_o_workflow')); } finally { if (!liveRun.active) button.disabled = false; }
});

stopWorkflowButton?.addEventListener('click', async () => {
  if (!liveRun.active || !liveRun.executionId) return;
  stopWorkflowButton.disabled = true;
  try {
    const response = await fetch('/api/automation-execution-cancel.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ automation_id: meta.automationId, execution_id: liveRun.executionId, csrf_token: meta.csrfToken }) });
    const result = await response.json(); if (!response.ok || result.ok !== true) throw new Error(result.error || GrupizoI18n.t('automations.editor.js.nao_foi_possivel_parar_a_execucao'));
    await refreshLiveExecution();
  } catch (error) {
    try { await refreshLiveExecution(); } catch {}
    if (liveRun.active) window.GrupizoToast.show('error', error instanceof Error ? error.message : GrupizoI18n.t('automations.editor.js.nao_foi_possivel_parar_a_execucao'));
  } finally { if (stopWorkflowButton && liveRun.active) stopWorkflowButton.disabled = false; }
});

function formatTimestamp(value) { if (!value) return '—'; let normalized = String(value).replace(' ', 'T').replace(/(\.\d{3})\d+$/, '$1'); if (!/(?:Z|[+-]\d{2}:?\d{2})$/i.test(normalized)) normalized += 'Z'; const date = new Date(normalized); return Number.isNaN(date.getTime()) ? String(value) : date.toLocaleString('pt-BR'); }
function formatDuration(value) { if (!Number.isFinite(Number(value))) return ''; const milliseconds = Number(value); return milliseconds < 1000 ? `${Math.round(milliseconds)} ms` : `${(milliseconds / 1000).toLocaleString('pt-BR', { maximumFractionDigits: 2 })} s`; }
function setEditorReadOnly(readOnly) {
  [nameInput, descriptionInput].forEach((input) => { if (input) input.readOnly = readOnly; });
  form.querySelectorAll('[data-undo],[data-redo],[data-execute-workflow],[data-automation-toggle],button[name="action"]').forEach((button) => { button.disabled = readOnly; });
}

const toggle = document.querySelector('[data-automation-toggle]');
toggle?.addEventListener('click', async () => {
  const active = toggle.dataset.active !== 'true'; toggle.disabled = true;
  try {
    const response = await fetch('/api/automation-status.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' }, body: JSON.stringify({ automation_id: meta.automationId, active, csrf_token: meta.csrfToken }) });
    const result = await response.json(); if (!response.ok || result.ok !== true) throw new Error(result.error || GrupizoI18n.t('automations.editor.js.falha_ao_alterar_status'));
    toggle.dataset.active = String(active); toggle.setAttribute('aria-checked', String(active)); toggle.classList.toggle('is-active', active); toggle.querySelector('span').textContent = active ? GrupizoI18n.t('automations.editor.js.ativo') : GrupizoI18n.t('automations.editor.ui.desativado');
  } catch (error) { window.GrupizoToast.show('error', error.message); } finally { toggle.disabled = false; }
});

let copiedNodes = null;

// A busca e os filtros pertencem somente à aba de execuções e não
// alteram o canvas nem o rascunho atual.
const runSearch = document.querySelector('[data-run-search]');
const runTrigger = document.querySelector('[data-run-trigger]');
const runPeriod = document.querySelector('[data-run-period]');
const runFilters = [...document.querySelectorAll('[data-run-filter]')];
let activeRunFilter = 'all';
const filterRuns = () => {
  const query = String(runSearch?.value || '').trim().toLocaleLowerCase('pt-BR');
  document.querySelectorAll('[data-run-status]').forEach((row) => {
    const statusMatches = activeRunFilter === 'all' || row.dataset.runStatus === activeRunFilter;
    const textMatches = !query || String(row.dataset.runSearchText || '').toLocaleLowerCase('pt-BR').includes(query);
    const triggerMatches = !runTrigger || runTrigger.value === 'all' || row.dataset.runTrigger === runTrigger.value;
    let periodMatches = true;
    if (runPeriod && runPeriod.value !== 'all') {
      const timestamp = Number(row.dataset.runTimestamp || 0) * 1000; const now = new Date();
      if (runPeriod.value === 'today') { const start = new Date(now.getFullYear(), now.getMonth(), now.getDate()).getTime(); periodMatches = timestamp >= start; }
      else periodMatches = timestamp >= Date.now() - Number(runPeriod.value) * 86400000;
    }
    row.hidden = !(statusMatches && textMatches && triggerMatches && periodMatches);
  });
};
runSearch?.addEventListener('input', filterRuns);
runTrigger?.addEventListener('change', filterRuns);
runPeriod?.addEventListener('change', filterRuns);
runFilters.forEach((button) => button.addEventListener('click', () => {
  activeRunFilter = button.dataset.runFilter || 'all';
  runFilters.forEach((item) => item.classList.toggle('is-active', item === button));
  filterRuns();
}));

document.addEventListener('keydown', (event) => {
  if (viewer.active) return;
  const typing = event.target instanceof HTMLInputElement || event.target instanceof HTMLTextAreaElement || event.target instanceof HTMLSelectElement;
  if (typing) return;
  if ((event.key === 'Delete' || event.key === 'Backspace')) { event.preventDefault(); state.removeSelected(); }
  if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'a') { event.preventDefault(); state.selectAll(); }
  if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'c') { event.preventDefault(); copiedNodes = state.copySelected(); }
  if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'v') { event.preventDefault(); state.pasteCopied(copiedNodes); }
  if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'd') { event.preventDefault(); state.duplicateSelected(); }
  if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'z' && !event.shiftKey) { event.preventDefault(); state.undo(); }
  if ((event.ctrlKey || event.metaKey) && (event.key.toLowerCase() === 'y' || (event.key.toLowerCase() === 'z' && event.shiftKey))) { event.preventDefault(); state.redo(); }
});

window.addEventListener('beforeunload', () => { if (saveState?.textContent === GrupizoI18n.t('automations.editor.js.alterado')) sync(); });
