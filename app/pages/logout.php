<?php
// Logout needs the session's CSRF token so a third-party page can't log you out.
if (hash_equals(csrf(), (string)($_GET['t'] ?? ''))) {
    $_SESSION = [];
    session_destroy();
    redirect('/login');
}
redirect('/');
