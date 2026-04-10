(function () {
	var registerBlockType = wp.blocks.registerBlockType;
	var el                = wp.element.createElement;
	var SelectControl     = wp.components.SelectControl;
	var Placeholder       = wp.components.Placeholder;
	var useBlockProps     = wp.blockEditor.useBlockProps;
	var __                = wp.i18n.__;

	var faqs = ( window.wpffFaqBlock && window.wpffFaqBlock.faqs ) || [];
	var selectOptions = [ { value: 0, label: __( '— Select FAQ —', 'wpff-faq' ) } ].concat( faqs );

	registerBlockType( 'wpff-faq/faq', {
		title:      __( 'FAQ', 'wpff-faq' ),
		icon:       'editor-help',
		category:   'widgets',
		attributes: {
			faqId: { type: 'integer', default: 0 }
		},

		edit: function ( props ) {
			var blockProps = useBlockProps();
			var selected   = props.attributes.faqId;
			var label      = selected
				? ( selectOptions.find( function (o) { return o.value === selected; } ) || {} ).label || ''
				: '';

			return el(
				'div',
				blockProps,
				el(
					Placeholder,
					{
						icon:  'editor-help',
						label: __( 'FAQ Block', 'wpff-faq' ),
					},
					el( SelectControl, {
						value:    selected,
						options:  selectOptions,
						onChange: function ( val ) {
							props.setAttributes( { faqId: parseInt( val, 10 ) } );
						},
					} ),
					selected
						? el( 'p', { style: { margin: '8px 0 0', fontSize: '12px', color: '#757575' } },
							__( 'Rendered on the frontend: ', 'wpff-faq' ) + label
						)
						: null
				)
			);
		},

		save: function () {
			// Server-side rendered — no static save needed.
			return null;
		},
	} );
}());
