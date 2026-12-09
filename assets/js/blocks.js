/* KMBK Event Engine — Zero-Build Native Gutenberg Blocks */
(function (blocks, element, blockEditor, components, i18n, serverSideRender) {
	'use strict';

	var el = element.createElement;
	var __ = i18n.__;
	var InspectorControls = blockEditor.InspectorControls;
	var useBlockProps = blockEditor.useBlockProps;
	var PanelBody = components.PanelBody;
	var SelectControl = components.SelectControl;
	var ToggleControl = components.ToggleControl;
	var RangeControl = components.RangeControl;
	var TextControl = components.TextControl;
	var ColorPalette = components.ColorPalette;
	var ServerSideRender = serverSideRender;

	var meta = window.kmbkEventEngineBlocks || {};
	var categories = Array.isArray(meta.categories) ? meta.categories : [{ label: 'All Categories', value: '' }];
	var hasProViews = Boolean(meta.hasProViews);

	var viewOptions = [
		{ label: __('Month Grid', 'kmbk-event-engine'), value: 'month' },
		{ label: __('Upcoming List', 'kmbk-event-engine'), value: 'list' },
		{ label: __('Compact Agenda', 'kmbk-event-engine'), value: 'agenda' }
	];
	if (hasProViews) {
		viewOptions.splice(1, 0, { label: __('Week Grid (Pro)', 'kmbk-event-engine'), value: 'week' });
	}

	blocks.registerBlockType('kmbk-event-engine/calendar', {
		title: __('Event Calendar', 'kmbk-event-engine'),
		description: __('Fast, zero-bloat interactive calendar with recurring events, time zones, and Google/iCal sync.', 'kmbk-event-engine'),
		icon: 'calendar-alt',
		category: 'widgets',
		keywords: ['calendar', 'events', 'schedule', 'ical', 'google'],
		edit: function (props) {
			var a = props.attributes;
			var set = props.setAttributes;
			var blockProps = useBlockProps();

			return el(
				'div',
				blockProps,
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: __('Calendar Settings', 'kmbk-event-engine'), initialOpen: true },
						el(SelectControl, {
							label: __('Default View', 'kmbk-event-engine'),
							value: a.defaultView,
							options: viewOptions,
							onChange: function (v) { set({ defaultView: v }); }
						}),
						el(SelectControl, {
							label: __('Category Filter', 'kmbk-event-engine'),
							value: a.category,
							options: categories,
							onChange: function (v) { set({ category: v }); }
						}),
						el(ToggleControl, {
							label: __('Show View Switcher', 'kmbk-event-engine'),
							checked: a.showViewSwitcher,
							onChange: function (v) { set({ showViewSwitcher: v }); }
						}),
						el(ToggleControl, {
							label: __('Auto-Convert to Visitor Time Zone', 'kmbk-event-engine'),
							checked: a.autoLocalTimezone,
							onChange: function (v) { set({ autoLocalTimezone: v }); }
						}),
						el(ToggleControl, {
							label: __('Show Subscribe (.ics / Google) Menu', 'kmbk-event-engine'),
							checked: a.showSubscribe,
							onChange: function (v) { set({ showSubscribe: v }); }
						}),
						el(ToggleControl, {
							label: __('Show Per-Event Add Links', 'kmbk-event-engine'),
							checked: a.showAddLinks,
							onChange: function (v) { set({ showAddLinks: v }); }
						}),
						hasProViews && el(ToggleControl, {
							label: __('Show Live Search & Category Pills (Pro)', 'kmbk-event-engine'),
							checked: a.showFilters,
							onChange: function (v) { set({ showFilters: v }); }
						}),
						el('p', { style: { fontWeight: 600, marginBottom: '6px' } }, __('Accent Color', 'kmbk-event-engine')),
						el(ColorPalette, {
							value: a.accentColor || meta.defaultColor || '#2563eb',
							onChange: function (v) { set({ accentColor: v || '' }); }
						})
					)
				),
				el(ServerSideRender, {
					block: 'kmbk-event-engine/calendar',
					attributes: a
				})
			);
		},
		save: function () { return null; }
	});

	blocks.registerBlockType('kmbk-event-engine/upcoming-events', {
		title: __('Upcoming Events List', 'kmbk-event-engine'),
		description: __('Compact, timezone-aware list of upcoming events with Google & iCal links.', 'kmbk-event-engine'),
		icon: 'list-view',
		category: 'widgets',
		keywords: ['upcoming', 'events', 'calendar', 'schedule'],
		edit: function (props) {
			var a = props.attributes;
			var set = props.setAttributes;
			var blockProps = useBlockProps();

			return el(
				'div',
				blockProps,
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: __('Upcoming List Settings', 'kmbk-event-engine'), initialOpen: true },
						el(RangeControl, {
							label: __('Number of Events', 'kmbk-event-engine'),
							value: a.limit,
							min: 1,
							max: 25,
							onChange: function (v) { set({ limit: v }); }
						}),
						el(SelectControl, {
							label: __('Category Filter', 'kmbk-event-engine'),
							value: a.category,
							options: categories,
							onChange: function (v) { set({ category: v }); }
						}),
						el(ToggleControl, {
							label: __('Auto-Convert to Visitor Time Zone', 'kmbk-event-engine'),
							checked: a.autoLocalTimezone,
							onChange: function (v) { set({ autoLocalTimezone: v }); }
						}),
						el(ToggleControl, {
							label: __('Show + Google / + .ics Links', 'kmbk-event-engine'),
							checked: a.showAddLinks,
							onChange: function (v) { set({ showAddLinks: v }); }
						}),
						el(TextControl, {
							label: __('Empty State Message', 'kmbk-event-engine'),
							value: a.emptyText,
							onChange: function (v) { set({ emptyText: v }); }
						})
					)
				),
				el(ServerSideRender, {
					block: 'kmbk-event-engine/upcoming-events',
					attributes: a
				})
			);
		},
		save: function () { return null; }
	});
})(
	window.wp.blocks,
	window.wp.element,
	window.wp.blockEditor,
	window.wp.components,
	window.wp.i18n,
	window.wp.serverSideRender
);
