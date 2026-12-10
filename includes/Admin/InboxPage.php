<?php
namespace InquiryWarden\Admin;

use InquiryWarden\Database\Db;
use InquiryWarden\Permissions\Caps;

defined( 'ABSPATH' ) || exit;

/**
 * Unified submission inbox screen (Features 7-9). Static shell; data from REST.
 */
final class InboxPage {

	/** @return array<string,mixed> */
	public static function config(): array {
		$forms = array();
		foreach ( (array) Db::results( "SELECT id, name FROM {forms} WHERE status <> 'deleted' ORDER BY name ASC LIMIT 300" ) as $f ) {
			$forms[] = array(
				'id' => (int) $f->id,
				'name' => (string) $f->name,
			);
		}
		$builders = array();
		foreach ( \InquiryWarden\Adapters\Registry::all() as $slug => $adapter ) {
			$builders[ $slug ] = $adapter->label();
		}
		return array(
			'forms'      => $forms,
			'builders'   => (object) $builders,
			'canPrivate' => Caps::can( Caps::VIEW_PRIVATE_FIELDS ),
			'canExport'  => Caps::can( Caps::EXPORT ),
			'canImport'  => Caps::can( Caps::IMPORT ),
			'exportUrl'  => Caps::can( Caps::EXPORT ) ? \InquiryWarden\Submissions\Export::url() : '',
			'i18n'       => self::strings(),
		);
	}

	/** @return array<string,string> */
	public static function strings(): array {
		return array(
			'loaded'        => __( 'Submissions updated.', 'inquiry-warden' ),
			'loadError'     => __( 'The submissions could not be loaded.', 'inquiry-warden' ),
			'retry'         => __( 'Try again', 'inquiry-warden' ),
			'noneTitle'     => __( 'No submissions yet', 'inquiry-warden' ),
			'noneText'      => __( 'When a visitor sends a form from a supported builder, a copy is stored here.', 'inquiry-warden' ),
			'noMatchTitle'  => __( 'No submissions match your filters', 'inquiry-warden' ),
			'noMatchText'   => __( 'Try a different search or clear the filters.', 'inquiry-warden' ),
			/* translators: 1: first item, 2: last item, 3: total */
			'showing'       => __( 'Showing %1$d–%2$d of %3$d', 'inquiry-warden' ),
			/* translators: 1: current page, 2: total pages */
			'pageOf'        => __( 'Page %1$d of %2$d', 'inquiry-warden' ),
			'none'          => '—',
			'unread'        => __( 'Unread', 'inquiry-warden' ),
			'starred'       => __( 'Starred', 'inquiry-warden' ),
			'archived'      => __( 'Archived', 'inquiry-warden' ),
			'test'          => __( 'Test', 'inquiry-warden' ),
			'limitedSearch' => __( 'Your role cannot search private details, so the search only matched form names and page addresses.', 'inquiry-warden' ),
			'hiddenNote'    => __( 'Some values are hidden because your role cannot view private fields.', 'inquiry-warden' ),
			'details'       => __( 'Submission details', 'inquiry-warden' ),
			'dForm'         => __( 'Form', 'inquiry-warden' ),
			'dBuilder'      => __( 'Builder', 'inquiry-warden' ),
			'dSubmitted'    => __( 'Submitted', 'inquiry-warden' ),
			'dCaptured'     => __( 'Stored locally', 'inquiry-warden' ),
			'dStatus'       => __( 'Status', 'inquiry-warden' ),
			'dSource'       => __( 'Page', 'inquiry-warden' ),
			'dProcessing'   => __( 'Processing', 'inquiry-warden' ),
			'dSync'         => __( 'Cloud sync', 'inquiry-warden' ),
			'dVisitor'      => __( 'Visitor details', 'inquiry-warden' ),
			'dIp'           => __( 'IP address', 'inquiry-warden' ),
			'dUa'           => __( 'Browser', 'inquiry-warden' ),
			'dValues'       => __( 'Submitted values', 'inquiry-warden' ),
			'dAttachments'  => __( 'Attachments', 'inquiry-warden' ),
			'dTimeline'     => __( 'Delivery timeline', 'inquiry-warden' ),
			'tlState'       => array(
				'done'    => __( 'Done', 'inquiry-warden' ),
				'failed'  => __( 'Failed', 'inquiry-warden' ),
				'warn'    => __( 'Check', 'inquiry-warden' ),
				'unknown' => __( 'Unknown', 'inquiry-warden' ),
			),
			'dHistory'      => __( 'Status history', 'inquiry-warden' ),
			'dLogs'         => __( 'Related log entries', 'inquiry-warden' ),
			'notStored'     => __( 'Not stored (sensitive field)', 'inquiry-warden' ),
			'localOnly'     => __( 'Local only', 'inquiry-warden' ),
			'captured'      => __( 'Captured', 'inquiry-warden' ),
			'read'          => __( 'Read', 'inquiry-warden' ),
			'noValues'      => __( 'No values were stored.', 'inquiry-warden' ),
			'fieldCol'      => __( 'Field', 'inquiry-warden' ),
			'markRead'      => __( 'Mark as read', 'inquiry-warden' ),
			'markUnread'    => __( 'Mark as unread', 'inquiry-warden' ),
			'star'          => __( 'Star', 'inquiry-warden' ),
			'unstar'        => __( 'Remove star', 'inquiry-warden' ),
			'archive'       => __( 'Archive', 'inquiry-warden' ),
			'restore'       => __( 'Restore from archive', 'inquiry-warden' ),
			'flagError'     => __( 'The change could not be saved.', 'inquiry-warden' ),
			'notes'         => __( 'Internal notes', 'inquiry-warden' ),
			'noNotes'       => __( 'No notes yet. Notes are only visible to your team.', 'inquiry-warden' ),
			'noteLabel'     => __( 'Add a note', 'inquiry-warden' ),
			'addNote'       => __( 'Add note', 'inquiry-warden' ),
			'save'          => __( 'Save', 'inquiry-warden' ),
			'cancel'        => __( 'Cancel', 'inquiry-warden' ),
			'edit'          => __( 'Edit', 'inquiry-warden' ),
			'delete'        => __( 'Delete', 'inquiry-warden' ),
			'confirmDelete' => __( 'Confirm delete', 'inquiry-warden' ),
			'edited'        => __( 'edited', 'inquiry-warden' ),
			'noteError'     => __( 'The note could not be saved.', 'inquiry-warden' ),
			'valueCol'      => __( 'Value', 'inquiry-warden' ),
			'dupSuspected'  => __( 'Possible duplicate', 'inquiry-warden' ),
			'dupConfirmed'  => __( 'Duplicate', 'inquiry-warden' ),
			'dupNot'        => __( 'Not a duplicate', 'inquiry-warden' ),
			/* translators: %d: submission number */
			'dupOf'         => __( 'This looks like a repeat of submission #%d (same email or same answers, sent within a short time). Nothing is deleted automatically.', 'inquiry-warden' ),
			/* translators: %d: submission number */
			'dupOfConfirmed' => __( 'Marked as a duplicate of submission #%d.', 'inquiry-warden' ),
			/* translators: %d: submission number */
			'dupOfNot'      => __( 'Checked: this is not a duplicate of submission #%d.', 'inquiry-warden' ),
			'dupConfirmBtn' => __( 'Confirm duplicate', 'inquiry-warden' ),
			'dupNotBtn'     => __( 'Not a duplicate', 'inquiry-warden' ),
			'dupError'      => __( 'The classification could not be saved.', 'inquiry-warden' ),
			'download'      => __( 'Download', 'inquiry-warden' ),
			'att_blocked'   => __( 'Not stored: file type or size not allowed', 'inquiry-warden' ),
			'att_failed'    => __( 'Not stored: copy failed', 'inquiry-warden' ),
			'att_referenced' => __( 'File not available', 'inquiry-warden' ),
			'importHelp'    => __( 'Choose a .json or .csv file exported by Inquiry Warden. You will see a preview first; nothing is imported until you confirm, and existing submissions are never overwritten.', 'inquiry-warden' ),
			'importFile'    => __( 'File to import', 'inquiry-warden' ),
			'importPreview' => __( 'Preview', 'inquiry-warden' ),
			'importWorking' => __( 'Working…', 'inquiry-warden' ),
			/* translators: 1: valid rows, 2: duplicate rows, 3: invalid rows */
			'importSummary' => __( 'Ready to import: %1$d new, %2$d duplicates (skipped), %3$d invalid (skipped).', 'inquiry-warden' ),
			/* translators: %d: number of rows */
			'importConfirm' => __( 'Import %d submissions', 'inquiry-warden' ),
			/* translators: 1: inserted, 2: duplicates, 3: failed */
			'importDone'    => __( 'Import finished: %1$d added, %2$d skipped as duplicates, %3$d failed.', 'inquiry-warden' ),
			'importError'   => __( 'The file could not be processed.', 'inquiry-warden' ),
			'importNothing' => __( 'There is nothing new to import.', 'inquiry-warden' ),
			'importProblems' => __( 'First problems found', 'inquiry-warden' ),
			/* translators: 1: row number, 2: reason */
			'importRow'     => __( 'Row %1$d: %2$s', 'inquiry-warden' ),
		);
	}

	public static function render(): void {
		if ( ! Caps::can( Caps::VIEW_SUBMISSIONS ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'inquiry-warden' ), 403 );
		}
		?>
		<div class="wrap inqw-wrap">
			<div class="inqw-app" data-inqw="app">
				<?php Chrome::top( Menu::INBOX_SLUG ); ?>
				<header class="inqw-app__header">
					<div>
						<h1 class="inqw-app__title"><?php esc_html_e( 'Inbox', 'inquiry-warden' ); ?></h1>
						<p class="inqw-app__subtitle"><?php esc_html_e( 'Submissions from all supported form builders, stored on this site.', 'inquiry-warden' ); ?></p>
					</div>
					<div class="inqw-app__actions"><div class="inqw-segmented" role="group" aria-label="<?php esc_attr_e( 'Show', 'inquiry-warden' ); ?>" data-inqw="tabs">
						<button type="button" class="inqw-segmented__button" data-tab="inbox"><?php esc_html_e( 'Inbox', 'inquiry-warden' ); ?></button>
						<button type="button" class="inqw-segmented__button" data-tab="starred"><?php esc_html_e( 'Starred', 'inquiry-warden' ); ?></button>
						<button type="button" class="inqw-segmented__button" data-tab="archived"><?php esc_html_e( 'Archived', 'inquiry-warden' ); ?></button>
						<button type="button" class="inqw-segmented__button" data-tab="all"><?php esc_html_e( 'All', 'inquiry-warden' ); ?></button>
					</div>
					<div class="inqw-app__actions" data-inqw="export" hidden>
						<button type="button" class="inqw-button" data-inqw="import-open" hidden><?php esc_html_e( 'Import', 'inquiry-warden' ); ?></button>
						<button type="button" class="inqw-button" data-export="csv"><?php esc_html_e( 'Export CSV', 'inquiry-warden' ); ?></button>
						<button type="button" class="inqw-button" data-export="json"><?php esc_html_e( 'Export JSON', 'inquiry-warden' ); ?></button>
					</div></div>
				</header>

				<div data-inqw="notice" role="status" aria-live="polite"></div>
				<p class="inqw-app__live" data-inqw="live" role="status" aria-live="polite"></p>

				<section class="inqw-app__card" aria-label="<?php esc_attr_e( 'Submissions', 'inquiry-warden' ); ?>">
					<form class="inqw-toolbar" data-inqw="filters" role="search">
						<div class="inqw-toolbar__group inqw-toolbar__group--grow inqw-field">
							<label class="inqw-field__label" for="inqw-s-search"><?php esc_html_e( 'Search', 'inquiry-warden' ); ?></label>
							<input class="inqw-field__control" type="search" id="inqw-s-search" name="search" maxlength="200" placeholder="<?php esc_attr_e( 'Name, email, phone, form or page', 'inquiry-warden' ); ?>" autocomplete="off">
						</div>
						<div class="inqw-toolbar__group inqw-field">
							<label class="inqw-field__label" for="inqw-s-form"><?php esc_html_e( 'Form', 'inquiry-warden' ); ?></label>
							<select class="inqw-field__control" id="inqw-s-form" name="form_id"><option value=""><?php esc_html_e( 'All forms', 'inquiry-warden' ); ?></option></select>
						</div>
						<div class="inqw-toolbar__group inqw-field">
							<label class="inqw-field__label" for="inqw-s-builder"><?php esc_html_e( 'Builder', 'inquiry-warden' ); ?></label>
							<select class="inqw-field__control" id="inqw-s-builder" name="builder"><option value=""><?php esc_html_e( 'All builders', 'inquiry-warden' ); ?></option></select>
						</div>
						<div class="inqw-toolbar__group inqw-field">
							<label class="inqw-field__label" for="inqw-s-status"><?php esc_html_e( 'Status', 'inquiry-warden' ); ?></label>
							<select class="inqw-field__control" id="inqw-s-status" name="status">
								<option value=""><?php esc_html_e( 'Any', 'inquiry-warden' ); ?></option>
								<option value="unread"><?php esc_html_e( 'Unread', 'inquiry-warden' ); ?></option>
								<option value="read"><?php esc_html_e( 'Read', 'inquiry-warden' ); ?></option>
							</select>
						</div>
						<div class="inqw-toolbar__group inqw-field">
							<label class="inqw-field__label" for="inqw-s-dup"><?php esc_html_e( 'Duplicates', 'inquiry-warden' ); ?></label>
							<select class="inqw-field__control" id="inqw-s-dup" name="duplicate">
								<option value=""><?php esc_html_e( 'Any', 'inquiry-warden' ); ?></option>
								<option value="suspected"><?php esc_html_e( 'Possible duplicates', 'inquiry-warden' ); ?></option>
								<option value="confirmed"><?php esc_html_e( 'Confirmed duplicates', 'inquiry-warden' ); ?></option>
								<option value="not_duplicate"><?php esc_html_e( 'Marked as not duplicate', 'inquiry-warden' ); ?></option>
							</select>
						</div>
						<div class="inqw-toolbar__group inqw-field">
							<label class="inqw-field__label" for="inqw-s-from"><?php esc_html_e( 'From date', 'inquiry-warden' ); ?></label>
							<input class="inqw-field__control" type="date" id="inqw-s-from" name="date_from">
						</div>
						<div class="inqw-toolbar__group inqw-field">
							<label class="inqw-field__label" for="inqw-s-to"><?php esc_html_e( 'To date', 'inquiry-warden' ); ?></label>
							<input class="inqw-field__control" type="date" id="inqw-s-to" name="date_to">
						</div>
						<div class="inqw-toolbar__group inqw-field" data-inqw="custom-field" hidden>
							<label class="inqw-field__label" for="inqw-s-fkey"><?php esc_html_e( 'Field name', 'inquiry-warden' ); ?></label>
							<input class="inqw-field__control" type="text" id="inqw-s-fkey" name="field_key" maxlength="64" pattern="[A-Za-z0-9_\-]*" placeholder="your-message">
						</div>
						<div class="inqw-toolbar__group inqw-field" data-inqw="custom-field-value" hidden>
							<label class="inqw-field__label" for="inqw-s-fval"><?php esc_html_e( 'Field contains', 'inquiry-warden' ); ?></label>
							<input class="inqw-field__control" type="text" id="inqw-s-fval" name="field_value" maxlength="200">
						</div>
						<div class="inqw-toolbar__group">
							<button type="button" class="inqw-button" data-inqw="clear"><?php esc_html_e( 'Clear filters', 'inquiry-warden' ); ?></button>
						</div>
					</form>

					<div class="inqw-table__scroll">
						<table class="inqw-table" data-inqw="table">
							<caption class="inqw-app__live"><?php esc_html_e( 'Submissions', 'inquiry-warden' ); ?></caption>
							<thead class="inqw-table__head">
								<tr>
									<th scope="col" class="inqw-table__heading"><?php esc_html_e( 'From', 'inquiry-warden' ); ?></th>
									<th scope="col" class="inqw-table__heading inqw-table__heading--optional"><?php esc_html_e( 'Message', 'inquiry-warden' ); ?></th>
									<th scope="col" class="inqw-table__heading" data-sort-th="form" aria-sort="none"><button type="button" class="inqw-table__sort" data-sort="form"><?php esc_html_e( 'Form', 'inquiry-warden' ); ?></button></th>
									<th scope="col" class="inqw-table__heading inqw-table__heading--optional" data-sort-th="builder" aria-sort="none"><button type="button" class="inqw-table__sort" data-sort="builder"><?php esc_html_e( 'Builder', 'inquiry-warden' ); ?></button></th>
									<th scope="col" class="inqw-table__heading" data-sort-th="submitted_at" aria-sort="descending"><button type="button" class="inqw-table__sort" data-sort="submitted_at"><?php esc_html_e( 'Submitted', 'inquiry-warden' ); ?></button></th>
									<th scope="col" class="inqw-table__heading"><?php esc_html_e( 'Flags', 'inquiry-warden' ); ?></th>
								</tr>
							</thead>
							<tbody data-inqw="rows"></tbody>
						</table>
					</div>

					<div data-inqw="state" hidden></div>

					<div class="inqw-pagination" data-inqw="pagination" hidden>
						<span class="inqw-pagination__summary" data-inqw="summary"></span>
						<div class="inqw-pagination__controls">
							<button type="button" class="inqw-button" data-inqw="prev"><?php esc_html_e( 'Previous', 'inquiry-warden' ); ?></button>
							<span data-inqw="pageinfo"></span>
							<button type="button" class="inqw-button" data-inqw="next"><?php esc_html_e( 'Next', 'inquiry-warden' ); ?></button>
						</div>
					</div>
				</section>

				<dialog class="inqw-modal" data-inqw="dialog" aria-labelledby="inqw-s-dialog-title">
					<div class="inqw-modal__wrapper">
						<div class="inqw-modal__header">
							<h2 class="inqw-modal__title" id="inqw-s-dialog-title" data-inqw="dialog-title"></h2>
							<button type="button" class="inqw-button" data-inqw="dialog-close"><?php esc_html_e( 'Close', 'inquiry-warden' ); ?></button>
						</div>
						<div class="inqw-modal__body" data-inqw="dialog-body"></div>
					</div>
				</dialog>

				<dialog class="inqw-modal" data-inqw="import-dialog" aria-labelledby="inqw-import-title">
					<div class="inqw-modal__wrapper">
						<div class="inqw-modal__header">
							<h2 class="inqw-modal__title" id="inqw-import-title"><?php esc_html_e( 'Import submissions', 'inquiry-warden' ); ?></h2>
							<button type="button" class="inqw-button" data-inqw="import-close"><?php esc_html_e( 'Close', 'inquiry-warden' ); ?></button>
						</div>
						<div class="inqw-modal__body" data-inqw="import-body"></div>
					</div>
				</dialog>
			</div>
		</div>
		<?php
	}
}
