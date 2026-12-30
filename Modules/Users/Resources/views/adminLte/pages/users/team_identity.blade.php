<div class="d-flex align-items-center">
    <div class="d-none d-md-flex symbol symbol-circle symbol-40px overflow-hidden me-3">
        <span class="symbol-label bg-light-primary text-primary fw-bold">{{ mb_strtoupper(mb_substr($member->name,0,1)) }}</span>
    </div>
    <div class="d-flex flex-column team-contact">
        <a class="text-gray-800 text-hover-primary mb-1" href="{{ $manage }}">{{ $member->name }}</a>
        <span class="text-muted">{{ $member->email }}</span>
    </div>
</div>
