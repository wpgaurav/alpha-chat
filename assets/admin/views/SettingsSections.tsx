import { useState } from '@wordpress/element';
import {
	Button,
	CheckboxControl,
	Notice,
	SelectControl,
	TextControl,
	TextareaControl,
	ToggleControl,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

import {
	adminApi,
	ModelCatalog,
	Settings,
	SettingsMeta,
	TestResponse,
	TestResult,
} from '../api';

type Update = < K extends keyof Settings >(
	key: K,
	value: Settings[ K ]
) => void;

type SectionProps = {
	settings: Settings;
	meta: SettingsMeta;
	update: Update;
};

const LEVEL_LABELS: Record< string, string > = {
	off: __( 'Off', 'alpha-chat' ),
	low: __( 'Low', 'alpha-chat' ),
	medium: __( 'Medium', 'alpha-chat' ),
	high: __( 'High', 'alpha-chat' ),
};

function numberField( value: string, min: number, max: number ): number {
	const parsed = parseInt( value, 10 );
	if ( Number.isNaN( parsed ) ) {
		return min;
	}
	return Math.max( min, Math.min( max, parsed ) );
}

export function AnswersSection( { settings, meta, update }: SectionProps ) {
	return (
		<>
			<div className="alpha-chat-grid-2">
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Answer length', 'alpha-chat' ) }
					value={ settings.answer_length }
					options={ meta.answer_lengths }
					disabled={ meta.locked.includes( 'answer_length' ) }
					onChange={ ( value ) =>
						update(
							'answer_length',
							value as Settings[ 'answer_length' ]
						)
					}
				/>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'What Chat answers', 'alpha-chat' ) }
					value={ settings.topic_scope }
					options={ meta.topic_scopes }
					disabled={ meta.locked.includes( 'topic_scope' ) }
					onChange={ ( value ) =>
						update(
							'topic_scope',
							value as Settings[ 'topic_scope' ]
						)
					}
					help={
						settings.topic_scope === 'content'
							? __(
									'With nothing on the site to answer from, Chat says so in one sentence and never answers from general knowledge.',
									'alpha-chat'
							  )
							: undefined
					}
				/>
			</div>
			<div className="alpha-chat-toggles">
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __( 'Ask a clarifying question', 'alpha-chat' ) }
					help={ __(
						'When a question could mean clearly different things, ask one short question instead of guessing.',
						'alpha-chat'
					) }
					checked={ settings.ask_clarifying }
					onChange={ ( value ) => update( 'ask_clarifying', value ) }
				/>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __( 'Point to the contact form', 'alpha-chat' ) }
					help={ __(
						'When a person is needed (an order, billing, a bug) or the site does not cover a question, Chat suggests the contact button.',
						'alpha-chat'
					) }
					checked={ settings.suggest_handoff }
					disabled={ ! settings.contact_form_enabled }
					onChange={ ( value ) => update( 'suggest_handoff', value ) }
				/>
			</div>
			<TextareaControl
				__nextHasNoMarginBottom
				label={ __( 'Your rules', 'alpha-chat' ) }
				help={ __(
					'One per line, up to 20. They win over the built-in rules, except the rules about passwords and keys. Example: Mention the 30-day refund window when someone asks about pricing.',
					'alpha-chat'
				) }
				value={ settings.response_rules }
				rows={ 4 }
				disabled={ meta.locked.includes( 'response_rules' ) }
				onChange={ ( value ) => update( 'response_rules', value ) }
			/>
			<TextareaControl
				__nextHasNoMarginBottom
				label={ __( 'Extra instructions', 'alpha-chat' ) }
				help={ __(
					'Added after the rules: tone, persona, products to mention. Optional.',
					'alpha-chat'
				) }
				value={ settings.system_prompt }
				rows={ 3 }
				disabled={ meta.locked.includes( 'system_prompt' ) }
				onChange={ ( value ) => update( 'system_prompt', value ) }
			/>
		</>
	);
}

export function TasksSection( {
	settings,
	meta,
	update,
	catalog,
}: SectionProps & { catalog: ModelCatalog } ) {
	const withKeys = catalog.providers.filter( ( provider ) => {
		const key = ( settings as unknown as Record< string, unknown > )[
			provider.secret_key
		];
		return typeof key === 'string' && key !== '';
	} );

	return (
		<div className="alpha-chat-tasks">
			{ meta.tasks.map( ( task ) => {
				const choice = settings.task_models?.[ task.id ] ?? {
					model: 'same',
					reasoning: 'low',
				};
				const options = [
					{
						value: 'same',
						label: __( 'Same as answers', 'alpha-chat' ),
					},
					...( task.id === 'followups' || task.id === 'titles'
						? [
								{
									value: 'rules',
									label:
										task.id === 'followups'
											? __(
													'No model: built-in rules',
													'alpha-chat'
											  )
											: __(
													'No model: first words of the question',
													'alpha-chat'
											  ),
								},
						  ]
						: [] ),
					...withKeys.flatMap( ( provider ) =>
						provider.models.map( ( model ) => ( {
							value: provider.id + '|' + model.id,
							label: provider.label + ' · ' + model.label,
						} ) )
					),
				];
				const set = ( patch: Partial< typeof choice > ) => {
					const next = { ...choice, ...patch };
					update( 'task_models', {
						...( settings.task_models ?? {} ),
						[ task.id ]: next,
					} );
					// A title written by no model is the question's first words.
					if ( task.id === 'titles' && patch.model ) {
						update( 'ai_thread_titles', patch.model !== 'rules' );
					}
				};
				return (
					<div className="alpha-chat-grid-2" key={ task.id }>
						<SelectControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ task.label }
							help={ task.hint }
							value={ choice.model }
							options={ options }
							onChange={ ( value ) => set( { model: value } ) }
						/>
						<SelectControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __( 'Thinking', 'alpha-chat' ) }
							value={ choice.reasoning }
							disabled={ choice.model === 'rules' }
							options={ meta.reasoning.map( ( level ) => ( {
								value: level,
								label: LEVEL_LABELS[ level ] ?? level,
							} ) ) }
							onChange={ ( value ) =>
								set( { reasoning: value } )
							}
						/>
					</div>
				);
			} ) }
		</div>
	);
}

export function LimitsSection( { settings, meta, update }: SectionProps ) {
	const budget = settings.daily_token_budget;
	return (
		<>
			<div className="alpha-chat-grid-2">
				<TextControl
					__nextHasNoMarginBottom
					type="number"
					label={ __( 'Longest message (characters)', 'alpha-chat' ) }
					min={ 200 }
					max={ 8000 }
					value={ String( settings.message_max_chars ) }
					onChange={ ( value ) =>
						update(
							'message_max_chars',
							numberField( value, 200, 8000 )
						)
					}
				/>
				<TextControl
					__nextHasNoMarginBottom
					type="number"
					label={ __( 'Questions per conversation', 'alpha-chat' ) }
					help={ __(
						'After this many, the visitor starts a new conversation or contacts you.',
						'alpha-chat'
					) }
					min={ 2 }
					max={ 100 }
					value={ String( settings.max_turns ) }
					onChange={ ( value ) =>
						update( 'max_turns', numberField( value, 2, 100 ) )
					}
				/>
				<TextControl
					__nextHasNoMarginBottom
					type="number"
					label={ __( 'Daily token budget', 'alpha-chat' ) }
					help={ sprintf(
						/* translators: 1: tokens used today, 2: daily budget. */
						__(
							'Used today (UTC): %1$s of %2$s. When it runs out, Chat rests until tomorrow and offers the contact form. 0 means no limit.',
							'alpha-chat'
						),
						meta.budget_today.toLocaleString(),
						budget > 0
							? budget.toLocaleString()
							: __( 'no limit', 'alpha-chat' )
					) }
					min={ 0 }
					value={ String( budget ) }
					onChange={ ( value ) =>
						update(
							'daily_token_budget',
							numberField( value, 0, 50000000 )
						)
					}
				/>
				<TextControl
					__nextHasNoMarginBottom
					type="number"
					label={ __( 'Keep conversations (days)', 'alpha-chat' ) }
					help={ __(
						'Older conversations are deleted daily. 0 keeps them forever. Visitors who gave their email are covered by Tools → Export and Erase Personal Data.',
						'alpha-chat'
					) }
					min={ 0 }
					max={ 3650 }
					value={ String( settings.retention_days ) }
					onChange={ ( value ) =>
						update(
							'retention_days',
							numberField( value, 0, 3650 )
						)
					}
				/>
			</div>
		</>
	);
}

export function KnowledgeSection( { settings, meta, update }: SectionProps ) {
	const chosen = settings.knowledge_post_types ?? [];
	return (
		<>
			<p className="alpha-chat-section__desc">
				{ __(
					'Post types learned automatically: every published post now, and new or edited ones within 30 minutes. Other posts are learned only when you add them under Knowledge Base.',
					'alpha-chat'
				) }
			</p>
			<div className="alpha-chat-checklist">
				{ meta.post_types.map( ( type ) => (
					<CheckboxControl
						__nextHasNoMarginBottom
						key={ type.value }
						label={ type.label }
						checked={ chosen.includes( type.value ) }
						onChange={ ( checked ) =>
							update(
								'knowledge_post_types',
								checked
									? [ ...chosen, type.value ]
									: chosen.filter(
											( item ) => item !== type.value
									  )
							)
						}
					/>
				) ) }
			</div>
			<TextareaControl
				__nextHasNoMarginBottom
				label={ __( 'Custom fields to leave out', 'alpha-chat' ) }
				help={ __(
					'Chat learns excerpts, terms and custom fields (ACF and registered meta) with each post. List field names to skip, one per line or separated by commas.',
					'alpha-chat'
				) }
				value={ settings.knowledge_hidden_fields }
				rows={ 2 }
				onChange={ ( value ) =>
					update( 'knowledge_hidden_fields', value )
				}
			/>
		</>
	);
}

export function PlacementSection( { settings, meta, update }: SectionProps ) {
	const places = settings.launcher_places ?? [];
	const everywhere = places.includes( 'sitewide' );
	return (
		<div className="alpha-chat-placement">
			<p className="alpha-chat-devices__label">
				{ __( 'Show the floating button on', 'alpha-chat' ) }
			</p>
			<div className="alpha-chat-checklist">
				{ meta.placements.map( ( place ) => (
					<CheckboxControl
						__nextHasNoMarginBottom
						key={ place.value }
						label={ place.label }
						disabled={ everywhere && place.value !== 'sitewide' }
						checked={
							places.includes( place.value ) ||
							( everywhere && place.value !== 'sitewide' )
						}
						onChange={ ( checked ) =>
							update(
								'launcher_places',
								checked
									? [ ...places, place.value ]
									: places.filter(
											( item ) => item !== place.value
									  )
							)
						}
					/>
				) ) }
			</div>
			<div className="alpha-chat-grid-2">
				<TextareaControl
					__nextHasNoMarginBottom
					label={ __( 'Also on these addresses', 'alpha-chat' ) }
					help={ __(
						'One path per line. End with * for everything under it, such as /docs/*.',
						'alpha-chat'
					) }
					value={ settings.launcher_paths }
					rows={ 3 }
					onChange={ ( value ) => update( 'launcher_paths', value ) }
				/>
				<TextareaControl
					__nextHasNoMarginBottom
					label={ __( 'Never on these addresses', 'alpha-chat' ) }
					help={ __(
						'One path per line, such as /checkout/*. Wins over everything above.',
						'alpha-chat'
					) }
					value={ settings.launcher_exclude }
					rows={ 3 }
					onChange={ ( value ) =>
						update( 'launcher_exclude', value )
					}
				/>
			</div>
		</div>
	);
}

function ResultLine( {
	label,
	result,
}: {
	label: string;
	result: TestResult;
} ) {
	return (
		<li
			className={
				'alpha-chat-test__line ' + ( result.ok ? 'is-ok' : 'is-error' )
			}
		>
			<strong>{ label }:</strong> { result.message }
		</li>
	);
}

export function TestConnection( {
	settings,
	catalog,
	meta,
	onCatalog,
}: {
	settings: Settings;
	catalog: ModelCatalog;
	meta: SettingsMeta;
	onCatalog: (
		catalog: ModelCatalog,
		models: SettingsMeta[ 'models' ]
	) => void;
} ) {
	const [ testing, setTesting ] = useState( false );
	const [ refreshing, setRefreshing ] = useState( false );
	const [ result, setResult ] = useState< TestResponse | null >( null );
	const [ error, setError ] = useState( '' );

	const keys: Record< string, string > = {};
	for ( const provider of [ ...catalog.providers, ...catalog.embeddings ] ) {
		const value = ( settings as unknown as Record< string, unknown > )[
			provider.secret_key
		];
		if ( provider.secret_key && typeof value === 'string' ) {
			keys[ provider.id ] = value;
		}
	}

	async function test() {
		setTesting( true );
		setError( '' );
		setResult( null );
		try {
			const tasks: Record< string, string > = {};
			Object.entries( settings.task_models ?? {} ).forEach(
				( [ task, choice ] ) => {
					tasks[ task ] = choice.model;
				}
			);
			setResult(
				await adminApi.testConnection( {
					model: settings.llm_provider + '|' + settings.chat_model,
					embedding:
						settings.embedding_provider +
						'|' +
						settings.embedding_model,
					keys,
					tasks,
				} )
			);
		} catch ( caught ) {
			setError(
				caught instanceof Error ? caught.message : String( caught )
			);
		} finally {
			setTesting( false );
		}
	}

	async function refresh() {
		setRefreshing( true );
		setError( '' );
		try {
			const response = await adminApi.refreshModels();
			onCatalog( response.catalog, response.models );
		} catch ( caught ) {
			setError(
				caught instanceof Error ? caught.message : String( caught )
			);
		} finally {
			setRefreshing( false );
		}
	}

	const errors = Object.entries( meta.models.errors ?? {} );

	return (
		<div className="alpha-chat-test">
			<div className="alpha-chat-test__actions">
				<Button variant="secondary" onClick={ test } isBusy={ testing }>
					{ __( 'Test connection', 'alpha-chat' ) }
				</Button>
				<Button
					variant="tertiary"
					onClick={ refresh }
					isBusy={ refreshing }
				>
					{ __( 'Refresh model lists', 'alpha-chat' ) }
				</Button>
				{ meta.models.checked > 0 && (
					<span className="alpha-chat-test__meta">
						{ sprintf(
							/* translators: %s: date and time. */
							__( 'Model lists read %s.', 'alpha-chat' ),
							new Date(
								meta.models.checked * 1000
							).toLocaleString()
						) }
					</span>
				) }
			</div>
			{ errors.map( ( [ provider, message ] ) => (
				<Notice
					key={ provider }
					status="warning"
					isDismissible={ false }
				>
					{ provider }: { message }
				</Notice>
			) ) }
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ result && (
				<ul className="alpha-chat-test__results">
					<ResultLine
						label={ __( 'Answers', 'alpha-chat' ) }
						result={ result.chat }
					/>
					{ result.search && (
						<ResultLine
							label={ __( 'Search', 'alpha-chat' ) }
							result={ result.search }
						/>
					) }
					{ result.tasks.map( ( task ) => (
						<ResultLine
							key={ task.label }
							label={ task.label }
							result={ task.result }
						/>
					) ) }
				</ul>
			) }
			<p className="alpha-chat-section__desc">
				{ __(
					'Uses the keys typed above, or the saved ones. Nothing is saved.',
					'alpha-chat'
				) }
			</p>
		</div>
	);
}

export function lockedNotice( meta: SettingsMeta ) {
	if ( meta.locked.length === 0 ) {
		return null;
	}
	return (
		<Notice status="info" isDismissible={ false }>
			{ sprintf(
				/* translators: %s: comma-separated setting names. */
				__(
					'Set in wp-config.php and not editable here: %s.',
					'alpha-chat'
				),
				meta.locked.join( ', ' )
			) }
		</Notice>
	);
}
