/**
 * Migrate from Lasso: Run migration and Update from Lasso (F10 D13, AC22; Task 26O). Each press posts to the run
 * route until every family has run, one family per request, and shows the progress; a second tab gets the route's
 * "A migration is already running."; a run cut off continues on the next press. At the end the page reloads with the
 * new report.
 */

/**
 * A route's answer, or an Error with words an editor can act on. A server's own error page (a time-out, a 503) is no
 * JSON, and a dropped connection has no answer at all: both say what to do, `failed`, not the browser's parser's words
 * (staging 2026-11-30: Convert showed `Unexpected token '<', "<!DOCTYPE "... is not valid JSON`).
 *
 * @param {Promise<Response>} request The request.
 * @param {string}            failed  What to say when it gives no usable answer.
 * @return {Promise<Object>} The answer's body.
 */
const answerOf = async ( request, failed ) => {
	let response;
	try {
		response = await request;
	} catch ( error ) {
		throw Object.assign( new Error( failed ), { transient: true } );
	}
	const body = await response.json().catch( () => null );
	if ( ! response.ok || null === body || 'object' !== typeof body ) {
		// No usable answer, a server error, or 409 (the request the server cut off still holds the run's lock): worth
		// another try. A refusal with its own words (a 400) is not.
		const transient = null === body || 'object' !== typeof body || response.status >= 500 || 409 === response.status;
		throw Object.assign( new Error( ( body && body.message ) || failed ), { transient } );
	}
	return body;
};

/**
 * Waits before each new try after a request that gave no usable answer (seconds).
 */
const RETRY_WAITS = [ 5, 15, 30 ];

/**
 * A step of a run that continues where it stopped, tried again after a time-out, an error page, a dropped connection
 * or the lock of the request the server cut off: the run goes on by itself instead of stopping for "press again"
 * (staging 2026-11-30 and 2026-12-02: Convert stopped at 171 of 181 on a busy host, each time going on when pressed).
 * After the last wait the error stands and the button is pressed again, as before.
 *
 * @param {Function} request  Makes the request; called again for each try.
 * @param {Function} retrying Shown while waiting, with the seconds.
 * @return {Promise<*>} The step's answer.
 */
const withRetries = async ( request, retrying ) => {
	for ( let attempt = 0; ; attempt++ ) {
		try {
			return await request();
		} catch ( error ) {
			if ( ! error.transient || attempt >= RETRY_WAITS.length ) {
				throw error;
			}
			retrying( RETRY_WAITS[ attempt ] );
			await new Promise( ( resolve ) => window.setTimeout( resolve, RETRY_WAITS[ attempt ] * 1000 ) );
		}
	}
};

( function () {
	const root = document.querySelector( '[data-affibloom-migrate-run]' );
	if ( ! root ) {
		return;
	}
	const config = JSON.parse( root.getAttribute( 'data-affibloom-migrate-run' ) );
	const backup = root.querySelector( '[data-affibloom-migrate-backup]' );
	const buttons = root.querySelectorAll( '[data-affibloom-migrate-start]' );
	const status = root.querySelector( '[data-affibloom-migrate-status]' );

	const setBusy = ( busy ) => {
		buttons.forEach( ( button ) => {
			button.disabled = busy || ! backup.checked;
		} );
	};

	const say = ( text, error ) => {
		status.textContent = text;
		status.classList.toggle( 'affibloom-migrate__status--error', !! error );
	};

	const step = async ( update ) => {
		const body = await answerOf(
			fetch( config.url, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': config.nonce,
				},
				body: JSON.stringify( { update } ),
			} ),
			config.texts.failed
		);
		return body.data;
	};

	const run = async ( update ) => {
		setBusy( true );
		try {
			let done = false;
			while ( ! done ) {
				const result = await withRetries(
					() => step( update ),
					( seconds ) => say( config.texts.retrying.replace( '%d', seconds ) )
				);
				say(
					config.texts.progress
						.replace( '%1$s', config.names[ result.family ] || result.family )
						.replace( '%2$d', result.position )
						.replace( '%3$d', result.total )
				);
				done = result.done;
			}
			say( config.texts.done );
			window.location.reload();
		} catch ( error ) {
			say( error.message, true );
			setBusy( false );
		}
	};

	backup.addEventListener( 'change', () => setBusy( false ) );
	buttons.forEach( ( button ) => {
		button.addEventListener( 'click', () =>
			run( 'update' === button.getAttribute( 'data-affibloom-migrate-start' ) )
		);
	} );
	setBusy( false );
} )();

/**
 * Migrate from Lasso: the Content card (F10 AC28, F34 AC7; Task LM8). Convert posts to the convert route until every
 * place is done, one place per request, and shows "N of M"; a run cut off continues on the next press (the route keeps
 * the places). Revert puts one place back; Revert All goes through the list, one place per request. The routes answer
 * 409 while another migration, conversion or command runs.
 */
( function () {
	const root = document.querySelector( '[data-affibloom-migrate-content]' );
	if ( ! root ) {
		return;
	}
	const config = JSON.parse( root.getAttribute( 'data-affibloom-migrate-content' ) );
	const backup = root.querySelector( '[data-affibloom-content-backup]' );
	const convert = root.querySelector( '[data-affibloom-content-convert]' );
	const revertAll = root.querySelector( '[data-affibloom-content-revert-all]' );
	const status = root.querySelector( '[data-affibloom-content-status]' );
	const nothing = convert.hasAttribute( 'data-affibloom-nothing' );
	let busy = false;

	const setBusy = ( value ) => {
		busy = value;
		convert.disabled = busy || nothing || ! backup.checked;
		root.querySelectorAll( '[data-affibloom-content-revert], [data-affibloom-content-revert-all]' ).forEach( ( button ) => {
			button.disabled = busy;
		} );
	};

	const say = ( text, error ) => {
		status.textContent = text;
		status.classList.toggle( 'affibloom-migrate__status--error', !! error );
	};

	const post = async ( url, body, failed ) => {
		const answer = await answerOf(
			fetch( url, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': config.nonce },
				body: JSON.stringify( body ),
			} ),
			failed
		);
		return answer.data;
	};

	convert.addEventListener( 'click', async () => {
		setBusy( true );
		try {
			let done = false;
			let errors = 0;
			while ( ! done ) {
				const result = await withRetries(
					() => post( config.convert, { backup_confirmed: backup.checked }, config.texts.failed ),
					( seconds ) => say( config.texts.retrying.replace( '%d', seconds ) )
				);
				errors += result.errors;
				say( config.texts.progress.replace( '%1$d', result.position ).replace( '%2$d', result.total ) );
				done = result.done;
			}
			say( errors > 0 ? config.texts.errors : config.texts.done, errors > 0 );
			window.setTimeout( () => window.location.reload(), errors > 0 ? 4000 : 600 );
		} catch ( error ) {
			say( error.message, true );
			setBusy( false );
		}
	} );

	// One place back; the row goes when it is back, and stays (with a word why) when it was changed since.
	const revert = async ( item ) => {
		const title = item.getAttribute( 'data-affibloom-content-title' );
		const result = await post( config.revert, { place: item.getAttribute( 'data-affibloom-content-place' ) }, config.texts.revert_failed );
		if ( result.kept > 0 ) {
			say( config.texts.kept.replace( '%s', title ), true );
			return false;
		}
		item.remove();
		say( config.texts.reverted.replace( '%s', title ) );
		return true;
	};

	root.querySelectorAll( '[data-affibloom-content-revert]' ).forEach( ( button ) => {
		button.addEventListener( 'click', async () => {
			setBusy( true );
			try {
				await revert( button.closest( '[data-affibloom-content-place]' ) );
			} catch ( error ) {
				say( error.message, true );
			}
			setBusy( false );
		} );
	} );

	if ( revertAll ) {
		revertAll.addEventListener( 'click', async () => {
			// eslint-disable-next-line no-alert -- a plain confirmation before every place is put back.
			if ( ! window.confirm( config.texts.confirm ) ) {
				return;
			}
			setBusy( true );
			try {
				for ( const item of root.querySelectorAll( '[data-affibloom-content-place]' ) ) {
					await revert( item );
				}
				window.location.reload();
			} catch ( error ) {
				say( error.message, true );
				setBusy( false );
			}
		} );
	}

	backup.addEventListener( 'change', () => setBusy( busy ) );
	setBusy( false );
} )();

/**
 * Migrate from Lasso: Finish migration (Task LM10). The card's button opens Affibloom's modal (admin.js); its Finish
 * migration posts once with `confirmed`, and the page reloads to say the migration is finished. A refusal (the Check
 * card finds something, or another run holds a lock) shows the route's words on the card.
 */
( function () {
	const root = document.querySelector( '[data-affibloom-migrate-finish]' );
	const confirm = document.querySelector( '[data-affibloom-finish-confirm]' );
	if ( ! root || ! confirm ) {
		return;
	}
	const config = JSON.parse( root.getAttribute( 'data-affibloom-migrate-finish' ) );
	const status = root.querySelector( '[data-affibloom-finish-status]' );

	confirm.addEventListener( 'click', async () => {
		confirm.disabled = true;
		let message = config.texts.done;
		let failed = false;
		try {
			const response = await fetch( config.url, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': config.nonce },
				body: JSON.stringify( { confirmed: true } ),
			} );
			const answer = await response.json();
			if ( ! response.ok ) {
				failed = true;
				message = answer.message || config.texts.failed;
			}
		} catch ( error ) {
			failed = true;
			message = config.texts.failed;
		}
		window.affibloomModal.hide();
		status.textContent = message;
		status.classList.toggle( 'affibloom-migrate__status--error', failed );
		if ( failed ) {
			confirm.disabled = false;
			return;
		}
		window.setTimeout( () => window.location.reload(), 600 );
	} );
} )();
