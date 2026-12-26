$(async function () {
    const user = await authGuard();
    if (!user) return;

    $('body').show();
    $('#welcome-user').text(`Welcome, ${user.username}`);
    $('#user-stats').text(`Wins: ${user.wins} / Losses: ${user.losses}`);

    let pollTimer = null;
    let isSearching = false;
    let searchSeq = 0;
    let lastUserLobbyStatus = null;

    function startLobbyPolling() {
        stopLobbyPolling();
        pollTimer = setInterval(function () {
            searchLobbies(true);
        }, 5000);
    }

    function stopLobbyPolling() {
        if (pollTimer === null) return;
        clearInterval(pollTimer);
        pollTimer = null;
    }

    async function searchLobbies(silent = false) {
        const isSilent = silent === true;
        if (isSilent && isSearching) return;

        const currentSeq = ++searchSeq;
        isSearching = true;
        const $refreshButton = $('#refresh-lobbies-btn');

        if (!isSilent) {
            $refreshButton.prop('disabled', true);
            $('#lobbies-error').text('');
            $('#current-lobby-error').text('');
        }

        try {
            const response = await fetch('../api.php?__route=lobbies', {
                method: 'GET',
                credentials: 'same-origin'
            });
            const data = await response.json();

            if (currentSeq !== searchSeq) return;

            if (!response.ok || !data.success) {
                throw new Error(data.error || 'Failed to load lobbies.');
            }

            const currentStatus = data.user_lobby ? data.user_lobby.status : null;
            if (lastUserLobbyStatus === 'lobby' && currentStatus === 'active') {
                stopLobbyPolling();
                window.location.replace('board.html');
                return;
            }

            lastUserLobbyStatus = currentStatus;

            renderUserLobby(data.user_lobby);
            const $list = $('#lobbies-list').empty();

            if (!data.lobbies.length) {
                $list.append('<p class="empty-lobbies">No public lobbies available.</p>');
                return;
            }

            data.lobbies.forEach(function (lobby) {
                const $card = $('<article>', { class: 'lobby-card' });
                const $info = $('<div>').append(
                    $('<strong>').text(lobby.host_username),
                    $('<span>').text(
                        `Room ${lobby.room_code} • ${lobby.player_count}/${lobby.max_players} players • ` +
                        (lobby.status === 'active' ? 'In progress' : 'Waiting')
                    )
                );
                const $joinButton = $('<button>', {
                    type: 'button',
                    class: 'join-lobby-btn',
                    'data-lobby-id': lobby.id
                })
                    .text(
                        lobby.status === 'active'
                            ? 'In Progress'
                            : (data.user_lobby && Number(data.user_lobby.id) === Number(lobby.id) ? 'Your Lobby' : 'Join')
                    )
                    .prop('disabled', Boolean(data.user_lobby) || lobby.status === 'active');

                $card.append($info, $joinButton);
                $list.append($card);
            });
        } catch (err) {
            if (currentSeq !== searchSeq) return;
            console.error('Lobby search failed:', err);
            if (!isSilent) {
                $('#lobbies-error').text(err.message || 'Failed to load lobbies.');
            }
        } finally {
            if (currentSeq === searchSeq) {
                isSearching = false;
                $refreshButton.prop('disabled', false);
            }
        }
    }

    function renderUserLobby(lobby) {
        const $info = $('#current-lobby-info').empty();

        if (!lobby) {
            $info.hide();
            $('#create-lobby-form').show();
            $('#join-by-code-form').show();
            return;
        }

        $('#create-lobby-form').hide();
        $('#join-by-code-form').hide();
        const isHost = Number(lobby.host_user_id) === Number(user.id);
        const $members = $('<ul>', { class: 'lobby-members' });
        lobby.players.forEach(function (player) {
            const pawnClass = `pawn-swatch-${player.pawn.toLowerCase()}`;
            const $row = $('<li>').append(
                $('<span>', {
                    class: `pawn-swatch ${pawnClass}`,
                    'aria-hidden': 'true'
                }),
                $('<span>').text(`${player.username} — ${player.colour}`)
            );

            if (isHost && lobby.status === 'lobby' && player.player_type === 'bot') {
                const $difficulty = $('<select>', {
                    class: 'bot-difficulty-select',
                    'data-pawn': player.pawn,
                    'aria-label': `Difficulty for ${player.username}`
                }).append(
                    $('<option>', { value: 'easy' }).text('Easy'),
                    $('<option>', { value: 'normal' }).text('Normal'),
                    $('<option>', { value: 'hard' }).text('Hard')
                ).val(player.bot_difficulty || 'normal');
                $row.append(
                    $difficulty,
                    $('<button>', {
                        type: 'button',
                        class: 'remove-bot-btn',
                        'data-pawn': player.pawn
                    }).text('Remove')
                );
            }

            $members.append($row);
        });

        $info.append(
            $('<p>').append(
                $('<strong>').text(lobby.room_code)
            ),
            $('<p>').text(isHost ? 'You are the host' : `Host: ${lobby.host_username}`),
            $('<p>').text(`${lobby.player_count}/${lobby.max_players} players`),
            $('<p>').text(`${lobby.available_slots} open slot${lobby.available_slots === 1 ? '' : 's'}`),
            $('<p>').text(
                `${lobby.is_public ? 'Public' : 'Private'} • ` +
                (lobby.status === 'active' ? 'In progress' : 'Waiting')
            ),
            $('<h3>').text('Players'),
            $members
        );

        if (lobby.status === 'lobby' && isHost) {
            if (Number(lobby.available_slots) > 0) {
                $info.append(
                    $('<div>', { class: 'bot-controls' }).append(
                        $('<label>', { for: 'add-bot-difficulty' }).text('Bot difficulty'),
                        $('<select>', { id: 'add-bot-difficulty' }).append(
                            $('<option>', { value: 'easy' }).text('Easy'),
                            $('<option>', { value: 'normal', selected: true }).text('Normal'),
                            $('<option>', { value: 'hard' }).text('Hard')
                        ),
                        $('<button>', {
                            type: 'button',
                            id: 'add-bot-btn'
                        }).text('Add Bot')
                    )
                );
            }

            const canStart = Number(lobby.player_count) >= Number(lobby.max_players);
            $info.append(
                $('<button>', {
                    type: 'button',
                    id: 'start-game-btn',
                    disabled: !canStart
                }).text('Start Game')
            );
        }

        if (lobby.status === 'active') {
            $info.append(
                $('<button>', {
                    type: 'button',
                    id: 'enter-game-btn'
                }).text('Return to Game')
            );
        }

        if (lobby.status === 'lobby') {
            $info.append(
                $('<button>', {
                    type: 'button',
                    id: 'leave-lobby-btn'
                }).text('Leave Lobby')
            );
        }

        $info.show();
    }

    async function manageBot(details, $button) {
        $button.prop('disabled', true);
        $('#current-lobby-error').text('');

        try {
            const response = await fetch('../api.php?__route=lobbies/bots', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(details)
            });
            const data = await response.json();
            if (!response.ok || !data.success) {
                throw new Error(data.error || 'Failed to update bot settings.');
            }
            await searchLobbies(false);
        } catch (err) {
            console.error('Lobby bot update failed:', err);
            $('#current-lobby-error').text(err.message || 'Failed to update bot settings.');
            $button.prop('disabled', false);
        }
    }

    $('#current-lobby-info').on('click', '#add-bot-btn', function () {
        manageBot(
            { action: 'add', difficulty: $('#add-bot-difficulty').val() },
            $(this)
        );
    });

    $('#current-lobby-info').on('click', '.remove-bot-btn', function () {
        manageBot(
            { action: 'remove', pawn: $(this).data('pawn') },
            $(this)
        );
    });

    $('#current-lobby-info').on('change', '.bot-difficulty-select', function () {
        manageBot(
            {
                action: 'difficulty',
                pawn: $(this).data('pawn'),
                difficulty: $(this).val()
            },
            $(this)
        );
    });

    $('#create-lobby-form').on('submit', async function (event) {
        event.preventDefault();

        const $button = $('#create-lobby-btn').prop('disabled', true);
        $('#current-lobby-error').text('');

        try {
            const response = await fetch('../api.php?__route=lobbies', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    max_players: Number($('#create-max-players').val()),
                    is_public: $('#create-is-public').is(':checked')
                })
            });
            const data = await response.json();

            if (!response.ok || !data.success) {
                throw new Error(data.error || 'Failed to create lobby.');
            }

            lastUserLobbyStatus = 'lobby';
            await searchLobbies(false);
        } catch (err) {
            console.error('Lobby creation failed:', err);
            $('#current-lobby-error').text(err.message || 'Failed to create lobby.');
        } finally {
            $button.prop('disabled', false);
        }
    });

    async function joinLobby(details, $button, $error) {
        $button.prop('disabled', true);
        $error.text('');

        try {
            const response = await fetch('../api.php?__route=lobbies/join', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(details)
            });
            const data = await response.json();

            if (!response.ok || !data.success) {
                throw new Error(data.error || 'Failed to join lobby.');
            }

            lastUserLobbyStatus = 'lobby';
            await searchLobbies(false);
        } catch (err) {
            console.error('Lobby join failed:', err);
            $error.text(err.message || 'Failed to join lobby.');
        } finally {
            $button.prop('disabled', false);
        }
    }

    $('#lobbies-list').on('click', '.join-lobby-btn', function () {
        joinLobby(
            { lobby_id: Number($(this).data('lobby-id')) },
            $(this),
            $('#lobbies-error')
        );
    });

    $('#join-by-code-form').on('submit', function (event) {
        event.preventDefault();
        joinLobby(
            { room_code: $('#join-room-code').val().trim().toUpperCase() },
            $('#join-by-code-btn'),
            $('#current-lobby-error')
        );
    });

    $('#current-lobby-info').on('click', '#start-game-btn', async function () {
        const $button = $(this).prop('disabled', true);
        $('#current-lobby-error').text('');

        try {
            const response = await fetch('../api.php?__route=lobbies/start', {
                method: 'POST',
                credentials: 'same-origin'
            });
            const data = await response.json();

            if (!response.ok || !data.success) {
                throw new Error(data.error || 'Failed to start game.');
            }

            stopLobbyPolling();
            window.location.replace('board.html');
        } catch (err) {
            console.error('Lobby start failed:', err);
            $('#current-lobby-error').text(err.message || 'Failed to start game.');
            $button.prop('disabled', false);
            await searchLobbies(true);
        }
    });

    $('#current-lobby-info').on('click', '#enter-game-btn', function () {
        stopLobbyPolling();
        window.location.href = 'board.html';
    });

    $('#current-lobby-info').on('click', '#leave-lobby-btn', async function () {
        const $button = $(this).prop('disabled', true);
        $('#current-lobby-error').text('');

        try {
            const response = await fetch('../api.php?__route=lobbies/leave', {
                method: 'POST',
                credentials: 'same-origin'
            });
            const data = await response.json();

            if (!response.ok || !data.success) {
                throw new Error(data.error || 'Failed to leave lobby.');
            }

            lastUserLobbyStatus = null;
            await searchLobbies(false);
        } catch (err) {
            console.error('Lobby leave failed:', err);
            $('#current-lobby-error').text(err.message || 'Failed to leave lobby.');
            $button.prop('disabled', false);
        }
    });

    $(window).on('beforeunload', stopLobbyPolling);

    searchLobbies(false);
    startLobbyPolling();
    $('#refresh-lobbies-btn').on('click', function () {
        startLobbyPolling();
        searchLobbies(false);
    });

    $('#logout-btn').on('click', async function () {
        const $btn = $(this).prop('disabled', true);
        stopLobbyPolling();

        try {
            await fetch('../api.php?__route=auth/logout', {
                method: 'POST',
                credentials: 'same-origin'
            });
        } catch (err) {
            console.error('Logout request failed:', err);
        } finally {
            window.location.replace('../index.html');
        }
    });

    const $rulesModal = $('#rules-modal');

    $('#rules-btn').on('click', function () {
        $rulesModal.addClass('is-open');
    });

    $('#rules-close-btn, #rules-ok-btn').on('click', function () {
        $rulesModal.removeClass('is-open');
    });

    $rulesModal.on('click', function (event) {
        if (event.target === this) {
            $rulesModal.removeClass('is-open');
        }
    });

    $(document).on('keydown', function (event) {
        if (event.key === 'Escape' && $rulesModal.hasClass('is-open')) {
            $rulesModal.removeClass('is-open');
        }
    });
});