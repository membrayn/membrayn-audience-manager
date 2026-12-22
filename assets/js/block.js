/* Membrayn form block. No build step: uses the global wp.* packages. */
(function (wp) {
	'use strict';
	var el = wp.element.createElement;
	var SSR = wp.serverSideRender || (wp.components && wp.components.ServerSideRender);
	var forms = (window.MAM_BLOCK && window.MAM_BLOCK.forms) || [];

	wp.blocks.registerBlockType('membrayn/form', {
		title: 'Membrayn Form',
		description: 'Insert a form built with Membrayn Audience Manager.',
		icon: 'feedback',
		category: 'widgets',
		attributes: { formId: { type: 'number', default: 0 } },

		edit: function (props) {
			var id = props.attributes.formId;
			var options = [{ value: 0, label: 'Select a form…' }].concat(forms);
			var picker = el(wp.components.SelectControl, {
				label: 'Form',
				value: id,
				options: options,
				onChange: function (v) { props.setAttributes({ formId: parseInt(v, 10) || 0 }); }
			});
			var inspector = el(wp.blockEditor.InspectorControls, null, el(wp.components.PanelBody, { title: 'Form' }, picker));
			var body = id && SSR
				? el('div', { style: { pointerEvents: 'none' } }, el(SSR, { block: 'membrayn/form', attributes: props.attributes }))
				: el(wp.components.Placeholder, { icon: 'feedback', label: 'Membrayn Form' }, picker);
			return el(wp.element.Fragment, null, inspector, body);
		},

		save: function () { return null; }
	});
})(window.wp);
