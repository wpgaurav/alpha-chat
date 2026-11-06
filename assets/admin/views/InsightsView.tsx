import { useEffect, useState } from '@wordpress/element';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	Notice,
	Spinner,
	ToggleControl,
} from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';

import { adminApi, Insights } from '../api';

/**
 * Questions Chat could not answer from the site, grouped into topics by a model once a day
 * (when summaries are on), each with a page to write.
 */
export function InsightsView() {
	const [ data, setData ] = useState< Insights | null >( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );

	useEffect( () => {
		adminApi
			.getInsights()
			.then( setData )
			.catch( ( e: Error ) => setError( e.message ) );
	}, [] );

	async function summarize() {
		setBusy( true );
		setError( null );
		try {
			setData( await adminApi.summarizeInsights() );
		} catch ( e ) {
			setError( e instanceof Error ? e.message : String( e ) );
		} finally {
			setBusy( false );
		}
	}

	async function toggle( enabled: boolean ) {
		setError( null );
		try {
			await adminApi.saveSettings( { gap_summaries: enabled } );
			setData( ( previous ) =>
				previous ? { ...previous, enabled } : previous
			);
		} catch ( e ) {
			setError( e instanceof Error ? e.message : String( e ) );
		}
	}

	if ( ! data ) {
		return error ? (
			<Notice status="error" isDismissible={ false }>
				{ error }
			</Notice>
		) : (
			<Spinner />
		);
	}

	const summary = data.summary;

	return (
		<div className="alpha-chat-insights">
			{ error && (
				<Notice status="error" onRemove={ () => setError( null ) }>
					{ error }
				</Notice>
			) }

			<Card className="alpha-chat-section" size="small">
				<CardHeader className="alpha-chat-section__header">
					<div>
						<h2 className="alpha-chat-section__title">
							{ __(
								'What visitors could not find',
								'alpha-chat'
							) }
						</h2>
						<p className="alpha-chat-section__desc">
							{ sprintf(
								/* translators: %d: number of days. */
								__(
									'Questions from the last %d days that nothing on your site answered. Each topic suggests a page to write.',
									'alpha-chat'
								),
								data.days
							) }
						</p>
					</div>
				</CardHeader>
				<CardBody className="alpha-chat-section__body">
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __(
							'Summarize them daily with AI',
							'alpha-chat'
						) }
						help={ __(
							'Uses the model chosen for unanswered question summaries, and counts toward the daily token budget.',
							'alpha-chat'
						) }
						checked={ data.enabled }
						onChange={ toggle }
					/>
					<div className="alpha-chat-test__actions">
						<Button
							variant="secondary"
							onClick={ summarize }
							isBusy={ busy }
							disabled={ busy || data.questions.length === 0 }
						>
							{ __( 'Summarize now', 'alpha-chat' ) }
						</Button>
						{ summary && summary.at > 0 && (
							<span className="alpha-chat-test__meta">
								{ sprintf(
									/* translators: 1: date and time, 2: number of questions, 3: model ID. */
									__(
										'Last summary %1$s from %2$d questions (%3$s).',
										'alpha-chat'
									),
									new Date(
										summary.at * 1000
									).toLocaleString(),
									summary.questions,
									summary.model || '—'
								) }
							</span>
						) }
					</div>
					{ summary?.error && (
						<Notice status="warning" isDismissible={ false }>
							{ summary.error }
						</Notice>
					) }
					{ summary && summary.topics.length > 0 && (
						<ol className="alpha-chat-topics">
							{ summary.topics.map( ( topic ) => (
								<li key={ topic.topic }>
									<strong>{ topic.topic }</strong>{ ' ' }
									<span className="alpha-chat-topics__count">
										{ sprintf(
											/* translators: %d: number of questions. */
											_n(
												'%d question',
												'%d questions',
												topic.count,
												'alpha-chat'
											),
											topic.count
										) }
									</span>
									{ topic.summary && (
										<p>{ topic.summary }</p>
									) }
									{ topic.doc && (
										<p>
											{ __(
												'Page to write:',
												'alpha-chat'
											) }{ ' ' }
											<em>{ topic.doc }</em>
										</p>
									) }
									{ topic.examples.length > 0 && (
										<ul>
											{ topic.examples.map(
												( example ) => (
													<li key={ example }>
														“{ example }”
													</li>
												)
											) }
										</ul>
									) }
								</li>
							) ) }
						</ol>
					) }
				</CardBody>
			</Card>

			<Card className="alpha-chat-section" size="small">
				<CardHeader className="alpha-chat-section__header">
					<h2 className="alpha-chat-section__title">
						{ __( 'Unanswered questions', 'alpha-chat' ) }
					</h2>
				</CardHeader>
				<CardBody className="alpha-chat-section__body">
					{ data.questions.length === 0 ? (
						<p>
							{ __(
								'None. Chat found something on your site for every question.',
								'alpha-chat'
							) }
						</p>
					) : (
						<table className="alpha-chat-table">
							<thead>
								<tr>
									<th>{ __( 'Date', 'alpha-chat' ) }</th>
									<th>{ __( 'Question', 'alpha-chat' ) }</th>
								</tr>
							</thead>
							<tbody>
								{ data.questions.map( ( row, index ) => (
									<tr key={ row.thread + index }>
										<td>
											{ new Date(
												row.at.replace( ' ', 'T' ) + 'Z'
											).toLocaleString() }
										</td>
										<td>{ row.question }</td>
									</tr>
								) ) }
							</tbody>
						</table>
					) }
				</CardBody>
			</Card>

			<p className="alpha-chat-section__desc">
				{ sprintf(
					/* translators: 1: tokens used today, 2: daily budget. */
					__( 'Tokens used today: %1$s of %2$s.', 'alpha-chat' ),
					data.budget.used.toLocaleString(),
					data.budget.limit > 0
						? data.budget.limit.toLocaleString()
						: __( 'no limit', 'alpha-chat' )
				) }
			</p>
		</div>
	);
}
