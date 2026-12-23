@if (!empty($accountDeletionScheduledFor))
    <div class="alert alert-warning account-deletion-banner d-flex flex-wrap align-items-center justify-content-between gap-2 mb-0 rounded-0">
        <span>Your account is scheduled for deletion on {{ $accountDeletionScheduledFor->copy()->utc()->format('Y-m-d H:i') }} UTC.</span>
        <form method="POST" action="/account/deletion/cancel" class="m-0">
            @csrf
            <button type="submit" class="btn btn-sm btn-outline-dark">Cancel deletion</button>
        </form>
    </div>
@endif
