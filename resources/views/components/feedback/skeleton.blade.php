{{--
    Linhas com shimmer para uma lista que o JavaScript vai preencher. O texto fica para leitores de tela.
    No JavaScript, o equivalente é GrupizoFeedback.skeleton(container, { rows, label }).
--}}
@props(['rows' => 3, 'label' => null])
<div {{ $attributes }} aria-busy="true">
    <ul class="gz-skeleton-list" aria-hidden="true">
        @for ($row = 0; $row < max(1, (int) $rows); $row++)
            <li class="gz-skeleton-row"><span class="gz-skeleton"></span><span class="gz-skeleton"></span></li>
        @endfor
    </ul>
    <span class="gz-visually-hidden" role="status">{{ is_string($label) && $label !== '' ? $label : __('common.feedback.loading') }}</span>
</div>
