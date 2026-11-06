import { useEffect, useState } from '@wordpress/element';
import { Button, Card, CardBody, Notice } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

import { adminApi, KnowledgeStatus as Status } from '../api';

/**
 * What Chat has learned by post type, the last 30-minute check, and how far a newly chosen
 * search model has been learned.
 */
export function KnowledgeStatus() {
	const [ status, setStatus ] = useState< Status | null >( null );
	const [ busy, setBusy ] = useState( '' );
	const [ error, setError ] = useState( '' );

	function load() {
		adminApi
			.getKnowledgeStatus()
			.then( setStatus )
			.catch( ( e: Error ) => setError( e.message ) );
	}

	useEffect( load, [] );

	async function forget( type: string, label: string ) {
		if (
			// eslint-disable-next-line no-alert
			! window.confirm(
				sprintf(
					/* translators: %s: post type name. */
					__(
						'Forget everything Chat learned from %s?',
						'alpha-chat'
					),
					label
				)
			)
		) {
			return;
		}
		setBusy( type );
		try {
			await adminApi.forgetType( type );
			load();
		} catch ( e ) {
			setError( e instanceof Error ? e.message : String( e ) );
		} finally {
			setBusy( '' );
		}
	}

	if ( ! status ) {
		return error ? (
			<Notice status="error" isDismissible={ false }>
				{ error }
			</Notice>
		) : null;
	}

	const rows = status.types.filter(
		( type ) => type.learned > 0 || type.nothing > 0
	);
	const { progress } = status.search;
	const switching =
		status.search.target !== '' &&
		status.search.active !== '' &&
		status.search.target !== status.search.active &&
		progress.total > 0;

	return (
		<Card className="alpha-chat-section alpha-chat-kb-status" size="small">
			<CardBody className="alpha-chat-section__body">
				{ error && (
					<Notice status="error" onRemove={ () => setError( '' ) }>
						{ error }
					</Notice>
				) }
				{ switching && (
					<Notice status="info" isDismissible={ false }>
						{ sprintf(
							/* translators: 1: posts learned, 2: posts to learn. */
							__(
								'Learning with the new search model: %1$d of %2$d posts done. Chat answers from the old passages until then.',
								'alpha-chat'
							),
							progress.total - progress.missing,
							progress.total
						) }
					</Notice>
				) }
				{ rows.length > 0 && (
					<table className="alpha-chat-table">
						<thead>
							<tr>
								<th>{ __( 'Post type', 'alpha-chat' ) }</th>
								<th>{ __( 'Learned', 'alpha-chat' ) }</th>
								<th>
									{ __( 'Nothing to learn', 'alpha-chat' ) }
								</th>
								<th>{ __( 'Published', 'alpha-chat' ) }</th>
								<th />
							</tr>
						</thead>
						<tbody>
							{ rows.map( ( type ) => (
								<tr key={ type.type }>
									<td>{ type.label }</td>
									<td>{ type.learned }</td>
									<td>{ type.nothing }</td>
									<td>{ type.published }</td>
									<td>
										{ type.learned > 0 && (
											<Button
												variant="link"
												isDestructive
												isBusy={ busy === type.type }
												onClick={ () =>
													forget(
														type.type,
														type.label
													)
												}
											>
												{ __(
													'Forget all',
													'alpha-chat'
												) }
											</Button>
										) }
									</td>
								</tr>
							) ) }
						</tbody>
					</table>
				) }
				<p className="alpha-chat-section__desc">
					{ status.sweep
						? sprintf(
								/* translators: 1: date and time, 2: posts learned, 3: posts unchanged, 4: posts waiting, 5: posts that failed. */
								__(
									'Last check %1$s: %2$d learned, %3$d unchanged, %4$d waiting, %5$d failed. Checks run every 30 minutes.',
									'alpha-chat'
								),
								new Date(
									status.sweep.time * 1000
								).toLocaleString(),
								status.sweep.learned,
								status.sweep.unchanged,
								status.sweep.waiting,
								status.sweep.failed
						  )
						: __(
								'Changed posts are learned again by a check every 30 minutes. It has not run yet.',
								'alpha-chat'
						  ) }
				</p>
			</CardBody>
		</Card>
	);
}
