<div class="table-wrap">
    <table class="data">
        <thead>
            <tr>
                <th>Business</th>
                <th>Lantsa</th>
                <th>Uploaded Files</th>
                <th>Submitted</th>
                <th>Status</th>
                <th>Action</th>
            </tr>
        </thead>
        <tbody>
            @forelse($applications as $app)
                <tr>
                    <td>
                        <strong>{{ $app['business'] }}</strong>
                        <br>
                        <small class="muted">Operator registration · {{ $app['owner'] ?? '' }}</small>
                    </td>
                    <td>
                        <strong>{{ $app['lantsa'] }}</strong>
                        <br>
                        <small class="muted">{{ $app['route'] ?? 'Pending route assignment' }}</small>
                    </td>
                    <td class="nowrap">
                        @if(count($app['documents'] ?? []) > 0)
                            <a href="{{ route('admin.approvals.files', [$app['id'], 0]) }}" class="btn btn-outline btn-sm">
                                @include('partials.icon', ['name' => 'file']) {{ count($app['documents']) }} PDF {{ count($app['documents']) === 1 ? 'file' : 'files' }}
                            </a>
                        @else
                            <span class="muted">No files</span>
                        @endif
                    </td>
                    <td class="muted nowrap">{{ $app['submitted'] }}</td>
                    <td class="nowrap">
                        <span class="badge {{ \App\Http\Controllers\Controller::badge($app['status']) }}">{{ $app['status'] }}</span>
                    </td>
                    <td class="nowrap">
                        <div class="action-group">
                            <a href="{{ route('admin.approvals.show', $app['id']) }}" class="btn btn-blue btn-sm">
                                Review @include('partials.icon', ['name' => 'arrow-right'])
                            </a>

                            @if(count($app['documents'] ?? []) > 0)
                                <a href="{{ route('admin.approvals.files', [$app['id'], 0]) }}" class="btn btn-outline btn-sm">
                                    Check Files
                                </a>
                            @endif

                            @if($app['status'] !== 'Rejected')
                                <form method="POST" action="{{ route('admin.approvals.decide', $app['id']) }}">
                                    @csrf
                                    <input type="hidden" name="decision" value="Rejected">
                                    <button type="submit" class="btn btn-outline-red btn-sm">Reject</button>
                                </form>
                            @endif

                            <form method="POST" action="{{ route('admin.approvals.delete', $app['id']) }}" onsubmit="return confirm('Delete this operator application permanently?');">
                                @csrf
                                <button type="submit" class="btn btn-danger-outline btn-sm" title="Delete application">
                                    @include('partials.icon', ['name' => 'trash']) Delete
                                </button>
                            </form>
                        </div>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="6" class="muted">No operator applications submitted yet.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
