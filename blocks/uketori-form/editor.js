(function (wp) {
	const el = wp.element.createElement;
	const __ = wp.i18n.__;
	const domain = 'uketori-connector';
	wp.blocks.registerBlockType('uketori/form', {
		apiVersion: 3,
		title: __('Uketoriフォーム', domain),
		category: 'widgets',
		icon: 'feedback',
		supports: { html: false },
		attributes: { id: { type: 'string', default: '' } },
		edit: function (props) {
			const wrapper = wp.blockEditor.useBlockProps();
			const forms = window.uketoriConnectorForms || [];
			const options = [{ label: __('フォームを選択', domain), value: '' }]
				.concat(forms.map(function (form) {
					return { label: form.title, value: form.id };
				}));
			if (props.attributes.id && !forms.some(function (form) { return form.id === props.attributes.id; })) {
				options.push({ label: __('設置済みのフォーム', domain), value: props.attributes.id });
			}
			return el('div', wrapper, el(wp.components.Placeholder, {
				icon: 'feedback',
				label: __('Uketoriフォーム', domain),
			}, forms.length || props.attributes.id ?
				el(wp.components.SelectControl, {
					label: __('フォーム', domain),
					value: props.attributes.id,
					options: options,
					onChange: function (id) { props.setAttributes({ id: id }); },
				}) :
				el('p', null, __('Uketori Connectorの設定でサイトを接続した後、Uketoriで公開フォームを作成してください。', domain))
			));
		},
		save: function () { return null; },
	});
})(window.wp);
