import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { readFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { createInterface } from 'node:readline';

const { mcpServers } = JSON.parse(readFileSync('.mcp.json', 'utf8'));

async function check(server, command, args, verify) {
    const child = spawn(command, args, {
        env: { ...process.env, ...server.env },
        stdio: ['pipe', 'pipe', 'inherit'],
    });
    const lines = createInterface({ input: child.stdout });
    const pending = new Map();
    let sequence = 0;
    const rejectPending = (error) => {
        for (const { reject } of pending.values()) reject(error);
    };
    child.on('error', rejectPending);
    child.on('exit', () => rejectPending(new Error(`Servidor encerrou: ${command}`)));
    child.stdin.on('error', rejectPending);
    lines.on('line', (line) => {
        let response;
        try { response = JSON.parse(line); } catch { return; }
        const request = pending.get(response.id);
        if (!request) return;
        if (response.error) request.reject(new Error(JSON.stringify(response.error)));
        else request.resolve(response.result);
    });
    const send = (message) => child.stdin.write(JSON.stringify({ jsonrpc: '2.0', ...message }) + '\n');
    const call = async (method, params = {}) => {
        const id = ++sequence;
        let timer;
        try {
            return await new Promise((resolve, reject) => {
                timer = setTimeout(() => reject(new Error(`Timeout: ${command} ${method}`)), 20000);
                pending.set(id, { resolve, reject });
                send({ id, method, params });
            });
        } finally {
            pending.delete(id);
            clearTimeout(timer);
        }
    };
    try {
        const init = await call('initialize', {
            protocolVersion: '2025-03-26',
            capabilities: {},
            clientInfo: { name: 'grupizo-mcp-smoke', version: '1.0.0' },
        });
        assert.ok(init.serverInfo.name);
        send({ method: 'notifications/initialized' });
        await verify(call);
    } finally {
        lines.close();
        child.stdin.end();
        child.kill();
    }
}

const boost = mcpServers['laravel-boost'];
const phpArgs = JSON.parse(process.env.GRUPIZO_DEV_PHP_ARGS ?? '[]');
await check(boost, process.env.GRUPIZO_DEV_PHP ?? boost.command, [...phpArgs, ...boost.args], async (call) => {
    const { tools } = await call('tools/list');
    assert.deepEqual(tools.map(({ name }) => name), ['search-docs']);
    console.log('Laravel Boost: inicializado; única ferramenta exposta: search-docs.');
});

const fixture = createServer((_request, response) => {
    response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
    response.end('<!doctype html><title>Fixture Grupizo</title><h1>MCP Grupizo isolado</h1>');
});
fixture.listen(0, '127.0.0.1');
await once(fixture, 'listening');
try {
    const url = `http://127.0.0.1:${fixture.address().port}`;
    const playwright = mcpServers.playwright;
    const args = [...playwright.args];
    args[args.indexOf('--allowed-origins') + 1] = url;
    args.push('--snapshot-mode', 'none');
    if (process.env.GRUPIZO_DEV_BROWSER) args.push('--browser', process.env.GRUPIZO_DEV_BROWSER);
    await check(playwright, playwright.command, args, async (call) => {
        const result = await call('tools/call', { name: 'browser_navigate', arguments: { url } });
        assert.notEqual(result.isError, true, JSON.stringify(result.content));
        assert.match(JSON.stringify(result.content), /Fixture Grupizo/);
        const heading = await call('tools/call', {
            name: 'browser_evaluate',
            arguments: { function: "() => document.querySelector('h1').textContent" },
        });
        assert.notEqual(heading.isError, true, JSON.stringify(heading.content));
        assert.match(JSON.stringify(heading.content), /MCP Grupizo isolado/);
        console.log('Playwright: navegador headless abriu a fixture local e encontrou o título.');
    });
} finally {
    fixture.close();
}
