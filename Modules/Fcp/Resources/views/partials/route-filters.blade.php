<nav class="fcp-route-filter" aria-label="Payment route">
    @foreach (['' => 'All routes', 'China' => 'China', 'Dubai' => 'Dubai'] as $value => $label)
        <a href="{{ route($routeName, array_merge(request()->except('page', 'route'), $value === '' ? [] : ['route' => $value])) }}"
            @if (request('route', '') === $value) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>
