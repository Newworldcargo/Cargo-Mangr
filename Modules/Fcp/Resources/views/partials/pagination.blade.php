@if ($records->hasPages())
    <div class="fcp-list-footer">
        <p class="mb-0">Showing {{ $records->firstItem() }}–{{ $records->lastItem() }} of {{ number_format($records->total()) }}</p>
        {{ $records->onEachSide(1)->links('pagination::bootstrap-4') }}
    </div>
@endif
