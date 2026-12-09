# Newsletter

A daily or weekly round-up by category, built from the site's own posts. Switch it off with the "Offer the newsletter sign-up" setting if the site has its own newsletter.

## Signing up

1. A visitor opens the sign-up from the Newsletter Button block, the panel, the footer link or `window.aceNudge.api.open( 'newsletter' )`.
2. If a minimum age is set, they are asked for a year of birth.
3. They choose categories (or none, for a bit of everything), daily or weekly, give an address and switch on the consent toggle.
4. The server stores a pending subscriber and sends a plain text confirmation email with the subject "Confirm your SITE newsletter".
5. The link opens a page with a "Confirm my subscription" button. Pressing it activates the subscription. Opening the link alone changes nothing, so mail scanners cannot confirm anyone.

Requests that are not confirmed within 7 days are deleted. The route answers the same way whether the address is new, already subscribed or suppressed, so it cannot be used to find out who is subscribed.

## What is sent

The digest job runs daily, at 08:00 site time, each run booking the next. Daily subscribers get the last day's posts each run, weekly subscribers the last 7 days' posts on Mondays (another day with `ace_nudge_digest_weekday`).

- Sections are the site's top categories: up to 8 top-level terms by post count, with same-named terms merged and "Uncategorised" left out. Change them with `ace_nudge_top_categories`.
- A subscriber who chose categories gets only those sections.
- Each section holds up to 3 posts, and a post appears once.
- Titles matching `ace_nudge_promo_pattern` are left out.
- If there is nothing to send, nothing is sent.

The subject is "Your SITE round-up". The HTML uses tables and inline styles, with colours, name and logo from `ace_nudge_brand`, and an optional footer from `ace_nudge_email_footer`:

```php
add_filter( 'ace_nudge_email_footer', function ( $html, $link_style ) {
	return 'Example News Ltd, 1 Example Street. <a style="' . esc_attr( $link_style ) . '" href="https://example.com/contact/">Contact us</a>';
}, 10, 2 );
```

Preview it without sending:

```
wp ace-nudge preview --days=7 > newsletter.html
```

## Unsubscribing

Every newsletter carries an unsubscribe link, a `List-Unsubscribe` header and a one-click `List-Unsubscribe-Post` header. The link opens a page with an Unsubscribe button; mail clients' one-click unsubscribe POSTs to the same address. Unsubscribing deletes the subscriber and their follows and leaves a hashed line in the consent log.

## Delivery

Mail goes through `wp_mail()`, one call per subscriber, inside the cron run. Use a proper mail transport and authenticate the sending domain with SPF, DKIM and DMARC. There is no send queue and no bounce or complaint handling yet: add hard bounces to the suppression list with `wp ace-nudge suppress`.

## A site's own newsletter

A site that already builds its own email can keep *NUDGE* for the parts that are easy to get wrong (sign-up, double opt-in, consent log, suppression, unsubscribe, erasure, expiry) and supply the content itself:

```php
// Newsletter only: no browser notification prompt, bell, follow bar or tour.
add_filter( 'ace_nudge_channels', fn() => array( 'email' ) );
// Weekly subscribers on Thursday.
add_filter( 'ace_nudge_digest_weekday', fn() => 4 );
// Leave out anyone who already gets the email another way.
add_filter( 'ace_nudge_digest_recipient', fn( $send, $sub ) => $send && ! my_site_already_mails( $sub->email ), 10, 2 );
// The site's own email, through its own queue.
add_filter( 'ace_nudge_digest_email', function ( $email, $sub, $cats, $days, $unsub ) {
	if ( 7 !== $days ) {
		return null;
	}
	$html = my_site_build_weekly( $unsub );
	if ( ! $html ) {
		return null;
	}
	return array( 'subject' => 'This week', 'html' => $html, 'sent' => (bool) my_site_queue_mail( $sub->email, 'This week', $html, $unsub ) );
}, 10, 5 );
// Keep the site's own records in step.
add_action( 'ace_nudge_email_confirmed', fn( $email ) => my_site_note_subscribed( $email ) );
add_action( 'ace_nudge_email_withdrawn', fn( $email, $reason ) => my_site_note_unsubscribed( $email, $reason ), 10, 2 );
```

With `push` left out, the Newsletter Button block and the panel are not printed either, so the site provides its own form that posts to `ace-nudge/v1/subscribe` with `channel: 'email'`, `email`, `consent: true`, `frequency` and an empty `website` field (see [the REST API](rest-api.md)). The answer is `{ "pending": true }` whatever happens. Show the `email` wording from `ace_nudge_wording` beside the consent box, because that is what the consent log records.

A site's email must carry the `$unsub` link and the `List-Unsubscribe` and `List-Unsubscribe-Post: List-Unsubscribe=One-Click` headers, as the default one does.
