$(async function () {
    const user = await authGuard();
    if (!user) return;

    $('body').show();

    function formatWinRate(wins, losses) {
        const total = wins + losses;
        if (total === 0) return '0%';
        return `${Math.round((wins / total) * 100)}%`;
    }

    function formatJoinedDate(rawDate) {
        if (!rawDate) return 'Member';
        const parsed = new Date(rawDate.replace(' ', 'T'));
        if (Number.isNaN(parsed.getTime())) {
            return `Joined ${rawDate}`;
        }
        return `Joined ${parsed.toLocaleDateString(undefined, {
            year: 'numeric',
            month: 'short',
            day: 'numeric'
        })}`;
    }

    const wins = Number(user.wins) || 0;
    const losses = Number(user.losses) || 0;
    const totalMatches = wins + losses;

    $('#profile-avatar').text(user.username ? user.username.charAt(0).toUpperCase() : '?');
    $('#profile-username').text(user.username || 'Player');
    $('#profile-joined').text(formatJoinedDate(user.created_at));
    $('#stat-matches').text(totalMatches);
    $('#stat-wins').text(wins);
    $('#stat-losses').text(losses);
    $('#stat-winrate').text(formatWinRate(wins, losses));

    async function loadLeaderboard() {
        const $body = $('#leaderboard-body').empty();
        $('#leaderboard-error').text('');

        try {
            const response = await fetch('../api.php?__route=users', {
                method: 'GET',
                credentials: 'same-origin'
            });
            const data = await response.json();

            if (!response.ok || !data.success || !Array.isArray(data.users)) {
                throw new Error(data.error || 'Failed to load leaderboard.');
            }

            if (!data.users.length) {
                $body.append(
                    $('<tr>').append(
                        $('<td>', { colspan: 5, class: 'empty-row' }).text('No players found.')
                    )
                );
                return;
            }

            data.users.forEach(function (entry, index) {
                const entryWins = Number(entry.wins) || 0;
                const entryLosses = Number(entry.losses) || 0;
                const isSelf = Number(entry.id) === Number(user.id);

                const $row = $('<tr>', {
                    class: isSelf ? 'is-current-user' : ''
                }).append(
                    $('<td>').text(index + 1),
                    $('<td>').text(isSelf ? `${entry.username} (You)` : entry.username),
                    $('<td>').text(entryWins),
                    $('<td>').text(entryLosses),
                    $('<td>').text(formatWinRate(entryWins, entryLosses))
                );

                $body.append($row);
            });
        } catch (err) {
            $('#leaderboard-error').text(err.message || 'Failed to load leaderboard.');
        }
    }

    $('#logout-btn').on('click', async function () {
        $(this).prop('disabled', true);

        try {
            await fetch('../api.php?__route=auth/logout', {
                method: 'POST',
                credentials: 'same-origin'
            });
        } catch {
        } finally {
            window.location.replace('../index.html');
        }
    });

    await loadLeaderboard();
});
