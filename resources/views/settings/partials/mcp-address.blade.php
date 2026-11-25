{{-- Endereço do servidor MCP com botão de copiar (antes $renderAddress em public/settings-mcp.php). --}}
<div class="mcp-address" data-mcp-url="{{ $url }}"><x-lucide-link aria-hidden="true" /><code>{{ $url }}</code><button type="button" data-mcp-copy>{{ __('settings.mcp.copy') }}</button></div>
