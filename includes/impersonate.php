<?php
/**
 * Signing in as somebody else.
 *
 * An administrator can open a staff account without that person's password —
 * to see what they see when they report something, and to put right what they
 * cannot. It is an ordinary support tool and it is also the most dangerous
 * button in the system, because every action taken while it is on looks, to
 * every other part of the application, exactly like that person acting for
 * themselves.
 *
 * Who may open whom:
 *
 *   Super Admin  →  anybody active, except another Super Admin.
 *   Admin        →  anybody active below the administration tier.
 *   Anyone else  →  nobody.
 *
 * An Admin is included deliberately, and it widens nothing. An Admin already
 * reaches the user editor and can set anybody's password, which is a way into
 * the same account by a worse road: it locks the real person out, and the log
 * records a password change rather than who was sitting in the account and
 * what they did. Given the choice between the two routes, the auditable one
 * should be the one that is there.
 *
 * So the whole design is about keeping that from being true:
 *
 *   · The real administrator is kept in the session the entire time. Nothing
 *     is forgotten and swapped; the account being acted as is laid *over* the
 *     one that is signed in, and taking it off is one click that cannot fail
 *     for want of a password.
 *   · Every entry in the audit log written during a session says who was
 *     really at the keyboard. "Amina deleted a vehicle" is a different fact
 *     from "the super administrator, acting as Amina, deleted a vehicle", and
 *     the log must not confuse the two.
 *   · A band across the top of every page says whose account this is. The
 *     single thing most likely to go wrong is somebody forgetting.
 *   · Starting and stopping are both recorded, against the real person.
 *   · Nobody at the top of the tree can be acted as by a peer. A Super Admin
 *     cannot be opened at all, and an Admin cannot be opened by another Admin.
 *     There is nothing to be gained — both roles already hold every key — and
 *     it would put one administrator's actions under another's name, which is
 *     the one thing an audit log must never allow.
 *   · Passwords cannot be changed while it is on. A super administrator may
 *     already set a password through the user editor, under their own name;
 *     doing it from inside somebody's account would record the victim as
 *     having done it themselves.
 */

require_once __DIR__ . '/functions.php';

/** Where the real administrator is kept while somebody else's account is open. */
const IMPERSONATOR_KEY = 'impersonator';

/** Is an account currently being acted as? */
function impersonating(): bool
{
    return !empty($_SESSION[IMPERSONATOR_KEY]['id']) && !empty($_SESSION['auth_user']['id']);
}

/** The real person at the keyboard: the administrator, if one is acting. */
function realUser(): ?array
{
    return impersonating() ? $_SESSION[IMPERSONATOR_KEY] : authUser();
}

/**
 * Whether this account may be acted as, and why not when it may not.
 *
 * @return array{ok:bool, error:string}
 */
function mayImpersonate(PDO $db, int $targetId): array
{
    $me = authUser();
    if (!$me) return ['ok' => false, 'error' => 'You are not signed in.'];

    if (impersonating()) {
        return ['ok' => false, 'error' => 'You are already acting as somebody. '
                                        . 'Return to your own account first.'];
    }
    // Deliberately the role itself, not hasRole(): hasRole() answers true for
    // every role the permissions table happens to let through, and this is
    // decided by the administration tier alone.
    $myRole = (string)($me['role'] ?? '');
    if ($myRole !== 'super_admin' && $myRole !== 'admin') {
        return ['ok' => false, 'error' => 'Only an administrator can open another account.'];
    }
    if ((int)$me['id'] === $targetId) {
        return ['ok' => false, 'error' => 'That is your own account.'];
    }

    try {
        $st = $db->prepare("SELECT id, name, username, role, status FROM users WHERE id = ? LIMIT 1");
        $st->execute([$targetId]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        return ['ok' => false, 'error' => 'That account could not be read.'];
    }
    if (!$t)                          return ['ok' => false, 'error' => 'No such account.'];
    if ($t['status'] !== 'active')    return ['ok' => false, 'error' => 'That account is not active.'];
    if ($t['role'] === 'super_admin') {
        return ['ok' => false, 'error' => 'A Super Admin cannot be acted as. The role already '
                                        . 'holds every key, and it would put one top-level '
                                        . 'account\'s actions under another\'s name.'];
    }
    if ($t['role'] === 'admin' && $myRole !== 'super_admin') {
        return ['ok' => false, 'error' => 'An Admin cannot open another Admin\'s account. '
                                        . 'Two peers wearing each other\'s names is exactly '
                                        . 'what the audit log cannot survive. A Super Admin can.'];
    }
    return ['ok' => true, 'error' => '', 'user' => $t];
}

/**
 * Opens the account. The administrator stays in the session underneath.
 *
 * @return array{ok:bool, error:string}
 */
function impersonateStart(PDO $db, int $targetId): array
{
    $check = mayImpersonate($db, $targetId);
    if (!$check['ok']) return ['ok' => false, 'error' => $check['error']];

    $me = authUser();
    try {
        $st = $db->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
        $st->execute([$targetId]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        return ['ok' => false, 'error' => 'That account could not be opened.'];
    }
    if (!$t) return ['ok' => false, 'error' => 'No such account.'];

    // Written while the administrator is still themselves, so the entry
    // carries their name rather than the name they are about to wear.
    logActivity('login', 'users', $targetId,
        'Opened the account of ' . $t['name'] . ' (' . $t['username'] . ') without a password.');

    session_regenerate_id(true);
    // Which part of the system the administrator was working in is theirs, not
    // the account's they are opening. They start where that person would.
    unset($_SESSION['workspace']);
    $_SESSION[IMPERSONATOR_KEY] = [
        'id'       => (int)$me['id'],
        'name'     => (string)($me['name'] ?? ''),
        'username' => (string)($me['username'] ?? ''),
        'role'     => (string)($me['role'] ?? ''),
        'since'    => time(),
    ];
    $_SESSION['auth_user'] = [
        'id'          => (int)$t['id'],
        'name'        => $t['name'],
        'username'    => $t['username'],
        'role'        => $t['role'],
        'linked_id'   => $t['linked_id'],
        'linked_type' => $t['linked_type'],
        'location_id' => $t['location_id'] ?? null,
    ];
    $_SESSION['last_activity']    = time();
    $_SESSION['sess_regenerated'] = time();

    /* Their last_login is deliberately not touched. It says when that person
       last signed in, and they did not. */
    return ['ok' => true, 'error' => ''];
}

/**
 * Takes the account off and gives the administrator their own back.
 *
 * Never fails for want of a password, and never leaves the session in a state
 * where somebody is stuck inside an account they cannot leave.
 */
function impersonateStop(PDO $db): array
{
    if (!impersonating()) return ['ok' => false, 'error' => 'You are not acting as anybody.'];

    $was  = $_SESSION['auth_user'];
    $real = $_SESSION[IMPERSONATOR_KEY];

    logActivity('logout', 'users', (int)($was['id'] ?? 0),
        'Closed the account of ' . ($was['name'] ?? '?') . ' (' . ($was['username'] ?? '?') . ').');

    try {
        $st = $db->prepare("SELECT * FROM users WHERE id = ? AND status = 'active' LIMIT 1");
        $st->execute([(int)$real['id']]);
        $me = $st->fetch(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) { $me = null; }

    unset($_SESSION[IMPERSONATOR_KEY]);
    unset($_SESSION['workspace']);   // and the account's workspace stays with it
    session_regenerate_id(true);

    if (!$me) {
        // Their own account has gone or been switched off while they were
        // inside somebody else's. Out entirely is the only safe answer.
        unset($_SESSION['auth_user']);
        return ['ok' => false, 'error' => 'Your own account is no longer active. Please sign in again.'];
    }

    $_SESSION['auth_user'] = [
        'id'          => (int)$me['id'],
        'name'        => $me['name'],
        'username'    => $me['username'],
        'role'        => $me['role'],
        'linked_id'   => $me['linked_id'],
        'linked_type' => $me['linked_type'],
        'location_id' => $me['location_id'] ?? null,
    ];
    $_SESSION['last_activity'] = time();
    return ['ok' => true, 'error' => ''];
}

/**
 * The things nobody may do from inside somebody else's account.
 *
 * Changing their password is the one that matters: a super administrator can
 * already set one through the user editor, under their own name, and doing it
 * from in here would write the account holder down as having done it
 * themselves — which is how an audit trail stops being worth reading.
 */
function impersonationForbids(string $what): bool
{
    if (!impersonating()) return false;
    return in_array($what, ['change_password', 'delete_account', 'change_role'], true);
}

/** The line to show when one of those is refused. */
function impersonationRefusal(): string
{
    $real = realUser();
    return 'You are acting as somebody else, so this cannot be done here. Return to '
         . ($real ? $real['name'] : 'your own account') . ' and do it from there, '
         . 'where it will be recorded under your own name.';
}
