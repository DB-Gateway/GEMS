<nav class="management-pagination {{ $paginationTop ? 'management-pagination--top' : '' }}" aria-label="{{ $paginationTop ? 'User directory pages above table' : 'User directory pages below table' }}">
    <span class="management-muted">{{ $total ? number_format(($page - 1) * $perPage + 1) : 0 }}&ndash;{{ number_format(min($page * $perPage, $total)) }} of {{ number_format($total) }} users <span aria-hidden="true">&middot;</span> Page {{ $page }} of {{ $lastPage }}</span>
    <form method="POST" action="{{ route('admin.users.read') }}#user-results" class="management-form management-pagination-form" data-admin-confirm="Read another page of portal users">
        @csrf
        <input type="hidden" name="tab" value="users">
        <input type="hidden" name="search" value="{{ $search ?? '' }}">
        <input type="hidden" name="filter" value="{{ $filter }}">
        <button type="submit" name="page" value="{{ max(1, $page - 1) }}" class="management-button management-button--secondary management-button--compact" @disabled($page <= 1)>&larr; Previous</button>
        <button type="submit" name="page" value="{{ min($lastPage, $page + 1) }}" class="management-button management-button--secondary management-button--compact" @disabled($page >= $lastPage)>Next &rarr;</button>
    </form>
</nav>
