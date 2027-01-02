<?php
/**
 * The page an invite link opens, built on the WordPress login screen.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

defined( 'ABSPATH' ) || exit;

add_action( 'login_form_agents_invite', __NAMESPACE__ . '\\agents_invite_page' );

/**
 * Link that opens an invite on this site.
 *
 * @param string $token Invite token.
 */
function agents_invite_url( string $token ): string {
	return add_query_arg(
		array(
			'action' => 'agents_invite',
			'token'  => $token,
		),
		site_url( 'wp-login.php', 'login' )
	);
}

/**
 * Say who invited the person, and to what.
 *
 * @param array<string,mixed> $invite Stored invite.
 * @phpstan-param AgentsChannelInvite $invite
 */
function agents_invite_summary( array $invite ): string {
	$inviter = get_userdata( $invite['invited_by'] );
	$channel = WP_Agent_Channel_Owner_Access::store()?->get_channel( $invite['channel_id'] );
	$labels  = array();
	foreach ( $invite['agents'] as $slug ) {
		$labels[] = \WP_Agent_Access::ALL_AGENTS === $slug ? __( 'all of its agents', 'agents-api' ) : wp_get_agent( $slug )?->get_label() ?? $slug;
	}
	$name    = $inviter instanceof \WP_User ? $inviter->display_name : '';
	$channel = agents_conversation_sessions_string_value( $channel['name'] ?? '' );
	$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	return array() === $labels
		/* translators: 1: person's name, 2: channel name, 3: site name. */
		? sprintf( __( '%1$s invited you to join #%2$s on %3$s.', 'agents-api' ), $name, $channel, $site )
		/* translators: 1: person's name, 2: channel name, 3: site name, 4: list of agent names. */
		: sprintf( __( '%1$s invited you to join #%2$s on %3$s and chat with %4$s.', 'agents-api' ), $name, $channel, $site, wp_sprintf( '%l', $labels ) );
}

/**
 * Email an invite's link to the address it is for.
 *
 * @param array<string,mixed> $invite Stored invite.
 * @param string              $token  Invite token.
 * @phpstan-param AgentsChannelInvite $invite
 */
function agents_send_invite_email( array $invite, string $token ): bool {
	$email = array(
		'to'      => $invite['email'],
		/* translators: %s: site name. */
		'subject' => sprintf( __( 'You are invited to %s', 'agents-api' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
		'message' => agents_invite_summary( $invite ) . "\n\n"
			. __( 'Accept the invite:', 'agents-api' ) . "\n" . agents_invite_url( $token ) . "\n\n"
			/* translators: %s: date. */
			. sprintf( __( 'The link works once, until %s.', 'agents-api' ), get_date_from_gmt( $invite['expires_gmt'], agents_conversation_sessions_string_value( get_option( 'date_format' ) ) ) ) . "\n"
			. ( $invite['parent_id'] > 0 ? __( 'If you did not ask to join, ignore this email.', 'agents-api' ) . "\n" : '' ),
		'headers' => '',
	);

	/**
	 * Filter the invite email.
	 *
	 * @param array{to:string,subject:string,message:string,headers:string} $email  Arguments for wp_mail().
	 * @param array<string,mixed>                                           $invite Invite, without its token.
	 */
	$email = apply_filters( 'agents_api_invite_email', $email, agents_invite_output( $invite ) );
	return wp_mail( $email['to'], $email['subject'], $email['message'], $email['headers'] );
}

/**
 * Whether this site makes accounts for people who accept an invite.
 *
 * @param array<string,mixed> $invite Stored invite.
 * @phpstan-param AgentsChannelInvite $invite
 */
function agents_invite_makes_accounts( array $invite ): bool {
	/**
	 * Filter whether the invite page can create accounts. A host whose accounts
	 * come from elsewhere turns this off, and the page asks people to log in.
	 *
	 * @param bool                $creates Whether the page creates accounts.
	 * @param array<string,mixed> $invite  Invite, without its token.
	 */
	return '' !== $invite['role'] && user_can( $invite['invited_by'], 'create_users' ) && apply_filters( 'agents_api_invite_creates_accounts', true, agents_invite_output( $invite ) );
}

/**
 * Whether accepting may create an account: the invite is for one address that
 * has none, and its sender can create users.
 *
 * @param array<string,mixed> $invite Stored invite.
 * @phpstan-param AgentsChannelInvite $invite
 */
function agents_invite_can_create_account( array $invite ): bool {
	return '' !== $invite['email'] && false === email_exists( $invite['email'] ) && agents_invite_makes_accounts( $invite );
}

/**
 * Whether a visitor may ask a link for an email that confirms their address.
 *
 * @param array<string,mixed> $invite Stored invite.
 * @phpstan-param AgentsChannelInvite $invite
 */
function agents_invite_takes_new_people( array $invite ): bool {
	return '' === $invite['email'] && agents_invite_makes_accounts( $invite );
}

/**
 * Email a visitor their own single-use invite, which confirms their address.
 *
 * The page answers the same way whatever happens here, so it never reveals who has an account.
 *
 * @param array<string,mixed> $invite Link the visitor opened.
 * @param string              $email  Address they entered.
 * @phpstan-param AgentsChannelInvite $invite
 */
function agents_send_invite_confirmation( array $invite, string $email ): bool {
	$store = agents_invite_store();
	/**
	 * Filter how many confirmation emails can be sent in a day.
	 *
	 * @param array{link:int,address:int} $limits Emails per link, and per address.
	 */
	$limits = apply_filters(
		'agents_api_invite_confirmation_limits',
		array(
			'link'    => 50,
			'address' => 3,
		)
	);
	if ( null === $store || $store->confirmations_today( $invite['id'] ) >= $limits['link'] || $store->confirmations_today( 0, $email ) >= $limits['address'] ) {
		return false;
	}
	$created = $store->create( $invite['channel_id'], $invite['agents'], $invite['role'], $email, $invite['invited_by'], (int) strtotime( $invite['expires_gmt'] . ' UTC' ), $invite['id'] );
	return null !== $created && agents_send_invite_email( $created['invite'], $created['token'] );
}

/**
 * Create the invited person's account. They sign in with their email address.
 *
 * @param array<string,mixed> $invite   Stored invite.
 * @param string              $name     Display name.
 * @param string              $password Chosen password.
 * @phpstan-param AgentsChannelInvite $invite
 */
function agents_create_invited_user( array $invite, string $name, string $password ): \WP_User|\WP_Error {
	if ( '' === $name || '' === $password ) {
		return new \WP_Error( 'agents_invite_incomplete', __( 'Enter your name and choose a password.', 'agents-api' ) );
	}
	$base   = str_pad( substr( (string) preg_replace( '/[^a-z0-9]/', '', strtolower( explode( '@', $invite['email'] )[0] ) ), 0, 40 ), 4, '0' );
	$login  = $base;
	$suffix = 1;
	while ( username_exists( $login ) ) {
		++$suffix;
		$login = $base . $suffix;
	}
	$id = wp_insert_user(
		array(
			'user_login'   => $login,
			'user_email'   => $invite['email'],
			'user_pass'    => $password,
			'display_name' => $name,
			'nickname'     => $name,
			'role'         => $invite['role'],
		)
	);
	return is_wp_error( $id ) ? $id : new \WP_User( $id );
}

/** Show an invite, and accept it when the person submits the form. */
function agents_invite_page(): void {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The token is the credential; the write below checks a nonce.
	$token = isset( $_REQUEST['token'] ) && is_string( $_REQUEST['token'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['token'] ) ) : '';
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	$invite = agents_invite_store()?->find_by_token( $token );
	$user   = wp_get_current_user();
	if ( null === $invite || ( 0 !== $invite['accepted_by'] && $user->ID !== $invite['accepted_by'] ) || ! agents_invite_stands( $invite ) ) {
		login_header( __( 'Invite', 'agents-api' ), '', agents_invite_invalid() );
		login_footer();
		exit;
	}

	$error  = null;
	$create = ! $user->exists() && agents_invite_can_create_account( $invite );
	if ( isset( $_POST['agents_invite_accept'] ) && ( $create || $user->exists() ) ) {
		check_admin_referer( 'agents_invite_' . $invite['id'] );
		$person = $user;
		if ( $create ) {
			$name = isset( $_POST['display_name'] ) && is_string( $_POST['display_name'] ) ? sanitize_text_field( wp_unslash( $_POST['display_name'] ) ) : '';
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Passwords are kept exactly as typed, slashed as core's own forms do.
			$password = isset( $_POST['pass1'] ) && is_string( $_POST['pass1'] ) ? $_POST['pass1'] : '';
			$person   = agents_create_invited_user( $invite, $name, $password );
		}
		$result = is_wp_error( $person ) ? $person : agents_accept_invite_as( $person, $token );
		if ( ! is_wp_error( $person ) && ! is_wp_error( $result ) ) {
			if ( $create ) {
				wp_set_auth_cookie( $person->ID );
			}

			/**
			 * Filter where a person lands after accepting an invite.
			 *
			 * @param string              $url    Destination on an allowed host.
			 * @param array<string,mixed> $invite Accepted invite, without its token.
			 */
			$url = apply_filters( 'agents_api_invite_redirect', home_url( '/' ), agents_invite_output( $invite ) );
			wp_safe_redirect( $url );
			exit;
		}
		$error = is_wp_error( $result ) ? $result : null;
	}

	$ask  = ! $user->exists() && agents_invite_takes_new_people( $invite );
	$sent = false;
	if ( $ask && isset( $_POST['agents_invite_email'] ) && is_string( $_POST['agents_invite_email'] ) ) {
		check_admin_referer( 'agents_invite_' . $invite['id'] );
		$email = strtolower( sanitize_email( wp_unslash( $_POST['agents_invite_email'] ) ) );
		if ( is_email( $email ) ) {
			agents_send_invite_confirmation( $invite, $email );
			$sent = true;
		} else {
			$error = new \WP_Error( 'agents_invite_invalid_email', __( 'Enter a valid email address.', 'agents-api' ) );
		}
	}

	$message = '<p class="message">' . esc_html( agents_invite_summary( $invite ) ) . '</p>';
	login_header( __( 'Invite', 'agents-api' ), $message, $error );
	if ( $create || $user->exists() ) {
		echo '<form method="post" action="' . esc_url( site_url( 'wp-login.php?action=agents_invite', 'login_post' ) ) . '">';
		wp_nonce_field( 'agents_invite_' . $invite['id'] );
		echo '<input type="hidden" name="token" value="' . esc_attr( $token ) . '">';
		if ( $create ) {
			echo '<p><label for="user_email">' . esc_html__( 'Email', 'agents-api' ) . '</label><input class="input" type="email" id="user_email" autocomplete="username" value="' . esc_attr( $invite['email'] ) . '" readonly></p>';
			echo '<p><label for="invite_name">' . esc_html__( 'Your name', 'agents-api' ) . '</label><input class="input" type="text" id="invite_name" name="display_name" autocomplete="name" required></p>';
			echo '<p><label for="pass1">' . esc_html__( 'Choose a password', 'agents-api' ) . '</label><input class="input" type="password" id="pass1" name="pass1" autocomplete="new-password" required></p>';
		} else {
			/* translators: %s: person's name. */
			echo '<p>' . esc_html( sprintf( __( 'You are signed in as %s.', 'agents-api' ), $user->display_name ) ) . '</p><br>';
		}
		echo '<p class="submit"><button type="submit" name="agents_invite_accept" value="1" class="button button-primary button-large">' . esc_html__( 'Accept invite', 'agents-api' ) . '</button></p></form>';
		if ( ! $create ) {
			echo '<p id="nav"><a href="' . esc_url( wp_logout_url( agents_invite_url( $token ) ) ) . '">' . esc_html__( 'Use a different account', 'agents-api' ) . '</a></p>';
		}
	} elseif ( $sent ) {
		echo '<form><p>' . esc_html__( 'Check your email for a link to join. It can take a few minutes. If you have asked several times today, use the last email you got.', 'agents-api' ) . '</p></form>';
	} elseif ( $ask ) {
		echo '<form method="post" action="' . esc_url( site_url( 'wp-login.php?action=agents_invite', 'login_post' ) ) . '">';
		wp_nonce_field( 'agents_invite_' . $invite['id'] );
		echo '<input type="hidden" name="token" value="' . esc_attr( $token ) . '">';
		echo '<p><label for="user_email">' . esc_html__( 'Your email address', 'agents-api' ) . '</label><input class="input" type="email" id="user_email" name="agents_invite_email" autocomplete="email" maxlength="100" required></p>';
		echo '<p class="submit"><button type="submit" class="button button-primary button-large">' . esc_html__( 'Email me a link to join', 'agents-api' ) . '</button></p></form>';
		echo '<p id="nav"><a href="' . esc_url( wp_login_url( agents_invite_url( $token ) ) ) . '">' . esc_html__( 'I have an account on this site', 'agents-api' ) . '</a></p>';
	} else {
		echo '<form><p>' . esc_html__( 'Log in to accept. If you have no account on this site, ask for an invite sent to your email address.', 'agents-api' ) . '</p><br>';
		echo '<p class="submit"><a class="button button-primary button-large" href="' . esc_url( wp_login_url( agents_invite_url( $token ) ) ) . '">' . esc_html__( 'Log in', 'agents-api' ) . '</a></p></form>';
	}
	login_footer();
	exit;
}
