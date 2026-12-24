<?php
/**
 * The Backup tab: the backup file's download, and the upload, preview and restore.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Admin;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Access;
use ReusableValues\Backup\BackupFile;
use ReusableValues\Backup\Exporter;
use ReusableValues\Backup\PreviewRow;
use ReusableValues\Backup\RestorePreview;
use ReusableValues\Log;
use ReusableValues\Messages;
use ReusableValues\RouteDetector;
use ReusableValues\Store\Actor;
use ReusableValues\Store\DbError;
use ReusableValues\Store\History;
use ReusableValues\Store\Outcome;
use ReusableValues\Store\ValueStore;

/**
 * Sends the backup file, and walks a person through restoring one: upload, preview, and a confirmation that carries only a random token and the checked names.
 *
 * The uploaded file is read from its temporary file and never kept. The rows of the preview wait in a transient of the person for one hour, and a transient is used once.
 */
final class BackupTab implements Tab {

	/**
	 * The posted action that downloads the file.
	 */
	public const DOWNLOAD = 'backup-download';

	/**
	 * The posted action that uploads a file and asks for its preview.
	 */
	public const UPLOAD = 'backup-upload';

	/**
	 * The posted action that restores the checked rows of a preview.
	 */
	public const CONFIRM = 'backup-confirm';

	/**
	 * The name of the file field.
	 */
	private const FILE_FIELD = 'rv_backup_file';

	/**
	 * How many characters of a value a preview row shows.
	 */
	private const SHORT = 200;

	/**
	 * How many characters before the first difference a cut text still shows.
	 */
	private const CONTEXT = 40;

	/**
	 * The most characters kept of the uploaded file's name.
	 */
	private const NAME_LENGTH = 255;

	/**
	 * The form of a preview's token: 20 letters and digits.
	 */
	private const TOKEN = '/\A[A-Za-z0-9]{20}\z/';

	/**
	 * The message of a refusal or a failed upload, as plain text, for {@see self::render()}.
	 *
	 * @var string|null
	 */
	private ?string $error = null;

	/**
	 * The preview to print: the token of its confirm form, the file's name and its rows.
	 *
	 * @var array{token:string,file:string,rows:list<PreviewRow>}|null
	 */
	private ?array $shown = null;

	/**
	 * Tells whether a path is a file PHP received as an upload.
	 *
	 * @var \Closure(string):bool
	 */
	private \Closure $isUploaded;

	/**
	 * Ends the request after the file.
	 *
	 * @var \Closure():void
	 */
	private \Closure $finish;

	/**
	 * Sends one header line.
	 *
	 * @var \Closure(string):void
	 */
	private \Closure $sendHeader;

	/**
	 * The output buffer level at construction, which a download goes back to.
	 *
	 * @var int
	 */
	private int $baseLevel;

	/**
	 * Creates the tab.
	 *
	 * @param ValueStore                 $store      The store, which judges and restores values.
	 * @param History                    $history    The history, for the preview.
	 * @param Exporter                   $exporter   Writes the file.
	 * @param RouteDetector              $detector   Tells how the request arrived.
	 * @param callable():void|null       $finish     Ends the request after the file. The default ends it with `exit`.
	 * @param callable(string):void|null $sendHeader Sends one header line. The default is PHP's `header()`.
	 * @param callable(string):bool|null $isUploaded Tells whether a path is an uploaded file. The default is PHP's `is_uploaded_file()`.
	 */
	public function __construct(
		private readonly ValueStore $store,
		private readonly History $history,
		private readonly Exporter $exporter,
		private readonly RouteDetector $detector,
		?callable $finish = null,
		?callable $sendHeader = null,
		?callable $isUploaded = null
	) {
		$this->baseLevel  = ob_get_level();
		$this->finish     = null === $finish
			? static function (): void {
				exit;
			}
			: \Closure::fromCallable( $finish );
		$this->sendHeader = null === $sendHeader
			? static function ( string $line ): void {
				header( $line );
			}
			: \Closure::fromCallable( $sendHeader );
		$this->isUploaded = null === $isUploaded
			? static fn( string $path ): bool => is_uploaded_file( $path )
			: \Closure::fromCallable( $isUploaded );
	}

	/**
	 * {@inheritDoc}
	 */
	public function slug(): string {
		return 'backup';
	}

	/**
	 * {@inheritDoc}
	 */
	public function title(): string {
		return __( 'Backup', 'reusable-values' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function isVisible(): bool {
		return Access::canManage();
	}

	/**
	 * {@inheritDoc}
	 */
	public function actions(): array {
		return array( self::UPLOAD, self::CONFIRM, self::DOWNLOAD );
	}

	/**
	 * Handles a posted download, upload or confirmation. Anything else is a request to look at the tab, and changes nothing.
	 */
	public function handle(): void {
		$this->error = null;
		$this->shown = null;
		$action      = $this->postedAction();
		if ( null === $action ) {
			if ( self::postWasTooLarge() ) {
				$this->error = Messages::text( 'upload_too_large', array( 'limit' => self::uploadLimit() ) );
			}
			return;
		}
		if ( ! Access::canManage() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do this.', 'reusable-values' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'reusable-values-' . $action, '_wpnonce' );

		match ( $action ) {
			self::DOWNLOAD => $this->download(),
			self::UPLOAD   => $this->upload(),
			default        => $this->confirm(),
		};
	}

	/**
	 * Prints the message, then the preview or the two forms.
	 */
	public function render(): void {
		$this->printMessage();
		if ( null !== $this->shown ) {
			$this->printPreview( $this->shown );
			return;
		}
		$this->printDownloadForm();
		$this->printUploadForm();
	}

	/**
	 * Gives the posted action when it is one this tab handles.
	 */
	private function postedAction(): ?string {
		if ( ! isset( $_POST[ Page::ACTION_FIELD ] ) || ! is_string( $_POST[ Page::ACTION_FIELD ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only finds which token to check.
			return null;
		}
		$action = sanitize_key( wp_unslash( $_POST[ Page::ACTION_FIELD ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- As above.

		return in_array( $action, $this->actions(), true ) ? $action : null;
	}

	/**
	 * Tells whether PHP threw the whole post away because it was larger than `post_max_size`: then both `$_POST` and `$_FILES` are empty.
	 */
	private static function postWasTooLarge(): bool {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( $_SERVER['REQUEST_METHOD'] ) : '';
		$length = isset( $_SERVER['CONTENT_LENGTH'] ) && is_string( $_SERVER['CONTENT_LENGTH'] ) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;

		return 'POST' === $method && array() === $_POST && array() === $_FILES && $length > 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only tells that nothing arrived.
	}

	/**
	 * Gives the size of the largest file this tab can take, as text: the smallest of `upload_max_filesize`, `post_max_size` and the plugin's own limit.
	 *
	 * Where `upload_max_filesize` is the smallest, it is given as the server writes it. It does not use `wp_max_upload_size()`, whose filter holds the media library's limits, which do not apply here. PHP takes a `post_max_size` of 0 as no limit.
	 */
	private static function uploadLimit(): string {
		$ini    = (string) ini_get( 'upload_max_filesize' );
		$upload = wp_convert_hr_to_bytes( $ini );
		$post   = wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) );
		$most   = min( $upload, $post > 0 ? $post : $upload, BackupFile::MAX_BYTES );

		return $most >= $upload ? $ini : (string) size_format( $most );
	}

	/**
	 * Sends the backup file, then ends the request.
	 */
	private function download(): void {
		// Nothing printed so far may end up in the file.
		while ( ob_get_level() > $this->baseLevel ) {
			ob_end_clean();
		}
		if ( ob_get_level() > 0 ) {
			ob_clean();
		}
		$started = false;
		$out     = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- The response itself, not a file.
		$emit    = function ( string $text ) use ( $out, &$started ): void {
			if ( ! $started ) {
				// Only now, because the exporter reads the values first: if that fails, the page can still say so.
				$started = true;
				( $this->sendHeader )( 'Content-Type: application/json; charset=utf-8' );
				( $this->sendHeader )( 'Content-Disposition: attachment; filename="reusable-values-backup-' . gmdate( 'Ymd-His' ) . '.json"' );
				( $this->sendHeader )( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
				( $this->sendHeader )( 'X-Content-Type-Options: nosniff' );
			}
			if ( false !== $out ) {
				fwrite( $out, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- The response itself, not a file.
			}
		};
		try {
			$this->exporter->write( $emit );
		} catch ( DbError $e ) {
			// Once the file has begun it ends here, so it is not valid JSON, and a restore refuses it.
			Log::event( 'backup_export_failed', array( 'message' => $e->getMessage() ) );
		}
		if ( false !== $out ) {
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- As above.
		}
		if ( ! $started ) {
			$this->error = self::unreadableText();
			return;
		}
		( $this->finish )();
	}

	/**
	 * Gives the message for values that the database could not give.
	 */
	private static function unreadableText(): string {
		return __( 'The values could not be read. Try again, and check the database if it keeps happening.', 'reusable-values' );
	}

	/**
	 * Reads the uploaded file, and keeps a preview of it.
	 */
	private function upload(): void {
		$upload = $this->readUpload();
		if ( null !== $upload['code'] ) {
			$this->error = 'upload_too_large' === $upload['code']
				? Messages::text( 'upload_too_large', array( 'limit' => self::uploadLimit() ) )
				: Messages::text( $upload['code'] );
			return;
		}
		$file = BackupFile::parse( $upload['text'] );
		if ( is_string( $file ) ) {
			$this->error = Messages::text( $file );
			return;
		}
		$this->keepPreview( $file, $upload['name'] );
	}

	/**
	 * Restores the checked rows of a kept preview.
	 *
	 * A refusal shows a new preview made from the file's rows and the site as it is now, with the reason above it.
	 */
	private function confirm(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- The token was checked in handle().
		$token = isset( $_POST['rv_token'] ) && is_string( $_POST['rv_token'] ) && 1 === preg_match( self::TOKEN, $_POST['rv_token'] ) ? $_POST['rv_token'] : '';
		$names = isset( $_POST['rv_names'] ) && is_array( $_POST['rv_names'] ) ? array_filter( array_map( 'strval', array_filter( wp_unslash( $_POST['rv_names'] ), 'is_string' ) ) ) : array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$kept = '' === $token ? false : get_transient( self::key( $token ) );
		if ( '' !== $token ) {
			delete_transient( self::key( $token ) ); // A preview is used once.
		}
		$file = is_array( $kept ) && isset( $kept['rows'], $kept['allowed'], $kept['file'], $kept['seen'] ) && is_array( $kept['rows'] ) && is_array( $kept['allowed'] ) && is_string( $kept['file'] ) && is_int( $kept['seen'] ) ? BackupFile::fromRows( $kept['rows'] ) : null;
		if ( ! is_array( $kept ) || null === $file ) {
			$this->error = Messages::text( 'backup_expired' );
			return;
		}

		$allowed = array_flip( array_map( 'strval', $kept['allowed'] ) );
		$chosen  = array_flip( array_map( 'strval', $names ) );
		$items   = array();
		foreach ( $file->rows as $row ) {
			if ( null !== $row['item'] && isset( $allowed[ $row['name'] ], $chosen[ $row['name'] ] ) ) {
				$items[] = $row['item'];
			}
		}
		$outcome = array() === $items
			? Outcome::refused( array( 'form' => 'nothing_to_restore' ) )
			: $this->store->restoreBackup( $items, $kept['seen'], $kept['file'], Actor::current( $this->detector->route() ) );
		if ( $outcome->saved ) {
			$restored = array();
			foreach ( $outcome->changes as $change ) {
				$restored[ $change->item->item ] = true;
			}
			wp_safe_redirect(
				Page::url(
					array(
						'tab'    => $this->slug(),
						'notice' => 'backup-restored',
						'count'  => count( $restored ),
					)
				)
			);
			exit;
		}
		$this->error = $this->refusalText( $outcome );
		$this->keepPreview( $file, $kept['file'] );
	}

	/**
	 * Makes the preview of a file, keeps its rows for an hour, and sets it to be printed.
	 *
	 * @param BackupFile $file The file.
	 * @param string     $name The file's name as it goes in the history.
	 */
	private function keepPreview( BackupFile $file, string $name ): void {
		try {
			$preview = RestorePreview::of( $file, $this->store, $this->history );
		} catch ( DbError $e ) {
			Log::event( 'read_failed', array( 'message' => $e->getMessage() ) );
			$this->error = ( $this->error ?? '' ) . ' ' . self::unreadableText();
			return;
		}
		$token   = wp_generate_password( 20, false );
		$allowed = array();
		foreach ( $preview->rows as $row ) {
			if ( $row->canRestore() ) {
				$allowed[] = $row->name;
			}
		}
		$kept = array(
			'file'    => $name,
			'seen'    => $preview->seenLatestId,
			'rows'    => $file->toKept(),
			'allowed' => $allowed,
		);
		if ( ! set_transient( self::key( $token ), $kept, HOUR_IN_SECONDS ) ) {
			$this->error = ( $this->error ?? '' ) . ' ' . __( 'The preview could not be kept. Try again.', 'reusable-values' );
			return;
		}
		$this->shown = array(
			'token' => $token,
			'file'  => $name,
			'rows'  => $preview->rows,
		);
	}

	/**
	 * Gives the name of the transient that keeps a person's preview.
	 *
	 * @param string $token The random part, 20 letters and digits.
	 */
	private static function key( string $token ): string {
		return 'reusable_values_preview_' . get_current_user_id() . '_' . $token;
	}

	/**
	 * Reads the upload, or says why it cannot be read.
	 *
	 * @return array{text:string,name:string,code:string|null} The file's text and name, or the code of the message.
	 */
	private function readUpload(): array {
		$fail  = static fn( string $code ): array => array(
			'text' => '',
			'name' => '',
			'code' => $code,
		);
		$entry = $_FILES[ self::FILE_FIELD ] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The token was checked in handle().
		if ( ! is_array( $entry ) || ! isset( $entry['error'], $entry['tmp_name'], $entry['name'] ) || ! is_int( $entry['error'] ) || ! is_string( $entry['tmp_name'] ) || ! is_string( $entry['name'] ) ) {
			return $fail( 'upload_none' );
		}
		if ( UPLOAD_ERR_NO_FILE === $entry['error'] ) {
			return $fail( 'upload_none' );
		}
		if ( UPLOAD_ERR_INI_SIZE === $entry['error'] || UPLOAD_ERR_FORM_SIZE === $entry['error'] ) {
			return $fail( 'upload_too_large' );
		}
		if ( UPLOAD_ERR_OK !== $entry['error'] || '' === $entry['tmp_name'] || ! ( $this->isUploaded )( $entry['tmp_name'] ) ) {
			return $fail( 'upload_failed' );
		}
		// One byte more than the limit, so that a file over it is seen to be over it without reading all of it.
		$text = file_get_contents( $entry['tmp_name'], false, null, 0, BackupFile::MAX_BYTES + 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local temporary file.
		if ( false === $text ) {
			return $fail( 'upload_failed' );
		}

		return array(
			'text' => $text,
			'name' => mb_substr( sanitize_file_name( $entry['name'] ), 0, self::NAME_LENGTH, 'UTF-8' ),
			'code' => null,
		);
	}

	/**
	 * Gives the sentence for a refused restore.
	 *
	 * @param Outcome $outcome The refusal.
	 */
	private function refusalText( Outcome $outcome ): string {
		$code = $outcome->errors['form'] ?? $outcome->errors['name'] ?? 'not_saved';
		$code = is_string( $code ) ? $code : 'not_saved';
		if ( 'changed_since' === $code ) {
			return Messages::text( 'backup_changed' );
		}
		if ( 'loop' === $code ) {
			return Messages::text( 'loop', array( 'names' => implode( ', ', $outcome->loop ) ) );
		}

		return self::reasonText( $code );
	}

	/**
	 * Gives the sentence for the reason a row cannot be restored.
	 *
	 * @param string $code The reason's code.
	 */
	private static function reasonText( string $code ): string {
		return match ( $code ) {
			'name_invalid'              => __( 'The name is not a valid name for a value.', 'reusable-values' ),
			'type_unknown'              => __( 'This plugin does not know the type of this value.', 'reusable-values' ),
			'type_fixed'                => __( 'The site has a value with this name and another type, and a type cannot be changed.', 'reusable-values' ),
			'type_differs_from_deleted' => __( 'A deleted value had this name with another type.', 'reusable-values' ),
			'limits_invalid'            => __( 'The limits in the file are damaged.', 'reusable-values' ),
			'label_blank'               => __( 'The label in the file is blank.', 'reusable-values' ),
			'label_too_long'            => __( 'The label in the file is longer than 200 characters.', 'reusable-values' ),
			'description_blank'         => __( 'The description in the file is blank.', 'reusable-values' ),
			'description_too_long'      => __( 'The description in the file is longer than 1,000 characters.', 'reusable-values' ),
			default                     => Messages::text( $code ),
		};
	}

	/**
	 * Prints the message of a refusal, or the notice after a finished restore.
	 */
	private function printMessage(): void {
		if ( null !== $this->error ) {
			printf( '<div class="notice notice-error" role="alert"><p>%s</p></div>', esc_html( trim( $this->error ) ) );
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- These arguments only choose a message.
		$notice = isset( $_GET['notice'] ) && is_string( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : '';
		$count  = isset( $_GET['count'] ) && is_string( $_GET['count'] ) ? absint( wp_unslash( $_GET['count'] ) ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( 'backup-restored' === $notice ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				/* translators: %d: how many values were restored. */
				esc_html( sprintf( _n( '%d value was restored from the backup file.', '%d values were restored from the backup file.', $count, 'reusable-values' ), $count ) )
			);
		}
	}

	/**
	 * Prints the form that downloads the file.
	 */
	private function printDownloadForm(): void {
		echo '<h2>' . esc_html__( 'Download a backup', 'reusable-values' ) . '</h2>';
		echo '<p>' . esc_html__( 'The file holds every value with its type, limits, label and description, and the whole history of values, products and coupons that you may see. Coupon codes are not in it.', 'reusable-values' ) . '</p>';
		echo '<p><strong>' . esc_html__( 'Store this file privately: it contains staff names.', 'reusable-values' ) . '</strong></p>';
		echo '<form method="post" action="' . esc_url( Page::url( array( 'tab' => $this->slug() ) ) ) . '" class="rv-backup-download">';
		$this->printHidden( self::DOWNLOAD );
		printf( '<p><button type="submit" class="button button-primary">%s</button></p></form>', esc_html__( 'Download the backup file', 'reusable-values' ) );
	}

	/**
	 * Prints the form that uploads a file.
	 */
	private function printUploadForm(): void {
		echo '<h2>' . esc_html__( 'Restore from a backup file', 'reusable-values' ) . '</h2>';
		echo '<p>' . esc_html__( 'Choose a file you downloaded here. You see what would change before anything is written. Only the values are restored: the history and the store\'s prices and coupons in the file are for reading.', 'reusable-values' ) . '</p>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( Page::url( array( 'tab' => $this->slug() ) ) ) . '" class="rv-backup-upload">';
		$this->printHidden( self::UPLOAD );
		printf( '<p><label for="rv-backup-file">%s</label> <input type="file" id="rv-backup-file" name="%s" accept=".json,application/json"></p>', esc_html__( 'Backup file', 'reusable-values' ), esc_attr( self::FILE_FIELD ) );
		printf(
			'<p class="description">%s</p>',
			/* translators: %s: the server's limit for an uploaded file, such as 64M. */
			esc_html( sprintf( __( 'This server accepts files of up to %s.', 'reusable-values' ), self::uploadLimit() ) )
		);
		printf( '<p><button type="submit" class="button button-primary">%s</button></p></form>', esc_html__( 'Show the preview', 'reusable-values' ) );
	}

	/**
	 * Prints the action and the token of a form.
	 *
	 * @param string $action The posted action.
	 */
	private function printHidden( string $action ): void {
		printf(
			'<input type="hidden" name="%1$s" value="%2$s"><input type="hidden" name="_wpnonce" value="%3$s">',
			esc_attr( Page::ACTION_FIELD ),
			esc_attr( $action ),
			esc_attr( wp_create_nonce( 'reusable-values-' . $action ) )
		);
	}

	/**
	 * Prints the preview with the form that confirms it.
	 *
	 * @param array{token:string,file:string,rows:list<PreviewRow>} $shown The preview.
	 */
	private function printPreview( array $shown ): void {
		printf(
			'<h2>%s</h2>',
			/* translators: %s: the backup file's name. */
			esc_html( sprintf( __( 'Preview of %s', 'reusable-values' ), $shown['file'] ) )
		);
		echo '<p>' . esc_html__( 'Nothing has been changed yet. Check the values to restore, then restore them. Values on the site that the file lacks are left alone.', 'reusable-values' ) . '</p>';
		echo '<form method="post" action="' . esc_url( Page::url( array( 'tab' => $this->slug() ) ) ) . '" class="rv-backup-confirm">';
		$this->printHidden( self::CONFIRM );
		printf( '<input type="hidden" name="rv_token" value="%s">', esc_attr( $shown['token'] ) );
		echo '<table class="wp-list-table widefat fixed striped rv-backup-preview"><caption class="screen-reader-text">' . esc_html__( 'The values in the file and what restoring each would do', 'reusable-values' ) . '</caption><thead><tr>';
		printf( '<td class="check-column"><span class="screen-reader-text">%s</span></td>', esc_html__( 'Restore', 'reusable-values' ) );
		foreach ( array( __( 'Value', 'reusable-values' ), __( 'What restoring would do', 'reusable-values' ), __( 'On the site now', 'reusable-values' ), __( 'In the file', 'reusable-values' ) ) as $heading ) {
			printf( '<th scope="col">%s</th>', esc_html( $heading ) );
		}
		echo '</tr></thead><tbody>';
		foreach ( $shown['rows'] as $position => $row ) {
			$this->printRow( $row, $position );
		}
		echo '</tbody></table>';
		printf(
			'<p><button type="submit" class="button button-primary">%1$s</button> <a class="button" href="%2$s">%3$s</a></p></form>',
			esc_html__( 'Restore the checked values', 'reusable-values' ),
			esc_url( Page::url( array( 'tab' => $this->slug() ) ) ),
			esc_html__( 'Cancel', 'reusable-values' )
		);
	}

	/**
	 * Prints one row of the preview.
	 *
	 * @param PreviewRow $row      The row.
	 * @param int        $position Its place in the table, for the checkbox's ID.
	 */
	private function printRow( PreviewRow $row, int $position ): void {
		printf( '<tr data-name="%1$s" data-status="%2$s">', esc_attr( $row->name ), esc_attr( $row->status ) );
		if ( $row->canRestore() ) {
			printf(
				'<th scope="row" class="check-column"><input type="checkbox" id="rv-restore-%1$d" name="rv_names[]" value="%2$s"%3$s><label for="rv-restore-%1$d" class="screen-reader-text">%4$s</label></th>',
				(int) $position,
				esc_attr( $row->name ),
				$row->checked ? ' checked' : '',
				/* translators: %s: the name of a value. */
				esc_html( sprintf( __( 'Restore %s', 'reusable-values' ), $row->name ) )
			);
		} else {
			echo '<th scope="row" class="check-column"></th>';
		}
		printf( '<td><code class="rv-name">%s</code>', esc_html( $row->name ) );
		if ( $row->required ) {
			printf( ' <span class="rv-tag rv-tag-required">%s</span>', esc_html__( 'Required', 'reusable-values' ) );
		}
		if ( '' !== $row->label ) {
			printf( '<br>%s', reusable_values_escape_text( self::short( $row->label ) ) );
		}
		if ( '' !== $row->description ) {
			printf( '<br><span class="description">%s</span>', reusable_values_escape_text( self::short( $row->description ) ) );
		}
		echo '</td><td>';
		echo esc_html( self::statusText( $row ) );
		if ( null !== $row->reason ) {
			printf( '<br><span class="rv-reason">%s</span>', esc_html( self::reasonText( $row->reason ) ) );
		}
		if ( $row->required && $row->canRestore() ) {
			printf( '<br><span class="description">%s</span>', esc_html__( 'Plugin code depends on this value, so only its value is restored. It starts unchecked.', 'reusable-values' ) );
		}
		if ( null !== $row->note ) {
			printf(
				'<br><span class="rv-note">%s</span>',
				/* translators: %s: the names of other values. */
				esc_html( sprintf( __( 'In a loop with: %s. Restoring all of them would make values contain each other, so the row starts unchecked.', 'reusable-values' ), $row->note ) )
			);
		}
		echo '</td>';
		if ( array() === $row->changes ) {
			printf( '<td>%s</td><td>%s</td></tr>', reusable_values_escape_text( self::short( $row->old ) ), reusable_values_escape_text( self::short( $row->new ) ) );
			return;
		}
		$old = '';
		$new = '';
		foreach ( $row->changes as $change ) {
			$texts = self::excerpts( $change['old'], $change['new'] );
			$name  = esc_html( self::fieldName( $change['field'] ) );
			$old  .= sprintf( '<div><strong>%s</strong> %s</div>', $name, reusable_values_escape_text( $texts[0] ) );
			$new  .= sprintf( '<div><strong>%s</strong> %s</div>', $name, reusable_values_escape_text( $texts[1] ) );
		}
		printf( '<td>%s</td><td>%s</td></tr>', $old, $new ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built above from escaped parts.
	}

	/**
	 * Gives the heading of a field that a row would change.
	 *
	 * @param string $field The field: value, type, limits, label or description.
	 */
	private static function fieldName( string $field ): string {
		return match ( $field ) {
			'value'       => __( 'Value:', 'reusable-values' ),
			'type'        => __( 'Type:', 'reusable-values' ),
			'limits'      => __( 'Limits:', 'reusable-values' ),
			'label'       => __( 'Label:', 'reusable-values' ),
			default       => __( 'Description:', 'reusable-values' ),
		};
	}

	/**
	 * Cuts two texts that differ for the table, around the place where they first differ, so that the difference is always in view.
	 *
	 * @param string $old The text on the site.
	 * @param string $new The text in the file.
	 * @return array{0:string,1:string}
	 */
	private static function excerpts( string $old, string $new ): array { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.newFound -- Old and new are the plain names.
		$longest = max( mb_strlen( $old, 'UTF-8' ), mb_strlen( $new, 'UTF-8' ) );
		if ( $longest <= self::SHORT ) {
			return array( $old, $new );
		}
		// Find the first byte that differs, then step back to the start of its character. Comparing character by character takes seconds on a long text.
		$byte = strspn( $old ^ $new, "\0" );
		while ( $byte > 0 && ( self::isInsideCharacter( $old, $byte ) || self::isInsideCharacter( $new, $byte ) ) ) {
			--$byte;
		}
		$start = max( 0, mb_strlen( substr( $old, 0, $byte ), 'UTF-8' ) - self::CONTEXT );

		return array( self::window( $old, $start ), self::window( $new, $start ) );
	}

	/**
	 * Tells whether a byte of a UTF-8 text continues a character that began before it.
	 *
	 * @param string $text The text.
	 * @param int    $at   The position of the byte.
	 */
	private static function isInsideCharacter( string $text, int $at ): bool {
		return $at < strlen( $text ) && 0x80 === ( ord( $text[ $at ] ) & 0xC0 );
	}

	/**
	 * Gives one window of a text, with dots where text was left out.
	 *
	 * @param string $text  The text.
	 * @param int    $start The first character.
	 */
	private static function window( string $text, int $start ): string {
		$part = mb_substr( $text, $start, self::SHORT, 'UTF-8' );

		return ( $start > 0 ? '...' : '' ) . $part . ( mb_strlen( $text, 'UTF-8' ) > $start + self::SHORT ? '...' : '' );
	}

	/**
	 * Gives what restoring a row would do, as a sentence.
	 *
	 * @param PreviewRow $row The row.
	 */
	private static function statusText( PreviewRow $row ): string {
		return match ( $row->status ) {
			PreviewRow::ADD    => __( 'Would be added.', 'reusable-values' ),
			PreviewRow::CHANGE => __( 'Would be changed.', 'reusable-values' ),
			PreviewRow::SAME   => __( 'The same as on the site.', 'reusable-values' ),
			default            => __( 'Cannot be restored.', 'reusable-values' ),
		};
	}

	/**
	 * Cuts a text for the table.
	 *
	 * @param string $text The text.
	 */
	private static function short( string $text ): string {
		return mb_strimwidth( $text, 0, self::SHORT, '...', 'UTF-8' );
	}
}
