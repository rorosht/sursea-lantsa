<div class="board">
    <table>
        <thead>
            <tr>
                <th>DEPARTURE TIME</th>
                <th>ARRIVAL TIME</th>
                <th>ROUTE (FROM – TO)</th>
                <th>VESSEL NAME</th>
                <th>SEATS AVAILABLE</th>
                <th class="right">TRIP STATUS</th>
            </tr>
        </thead>
        <tbody>
            @forelse($board as $row)
                <tr>
                    <td class="nowrap"><strong>{{ $row[0] }}</strong></td>
                    <td class="nowrap"><strong>{{ !empty($row[6]) ? $row[6] : '—' }}</strong></td>
                    <td>
                        <strong>{{ $row[5] ?? 'Surigao City' }}</strong>
                        <span class="arrow">→</span>
                        <strong class="dest">{{ $row[1] }}</strong>
                    </td>
                    <td>
                        <span class="vessel">@include('partials.icon', ['name' => 'ship']) {{ $row[2] }}</span>
                    </td>
                    <td>
                        <strong class="{{ $row[3] === 'Full' ? 'full-text' : '' }}">{{ $row[3] }}</strong>
                    </td>
                    <td class="right">
                        <span class="badge plain {{ \App\Http\Controllers\Controller::badge($row[4]) }}">{{ $row[4] }}</span>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="6" class="empty">No scheduled lantsa departures yet.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>

