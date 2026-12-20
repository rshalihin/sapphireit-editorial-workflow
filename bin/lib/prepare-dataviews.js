/**
 * Webpack loader for `@wordpress/dataviews/wp`, the library's build for
 * plugins. Two fixes:
 *
 * - It removes the inline source maps Emotion's development build leaves in
 *   strings, about 1 MB. They only help to debug the library's own styles.
 * - It gives the ids the library generates a prefix of their own. The library
 *   brings its own components, which count ids apart from the site's
 *   `wp-components`, so both made `inspector-checkbox-control-0` and a label
 *   could tick another control's checkbox.
 *
 * @param {string} source Module source.
 * @return {string} Fixed source.
 */
module.exports = function prepareDataviews( source ) {
	const idLine = 'const id = createId(object);';

	if ( source.split( idLine ).length !== 2 ) {
		throw new Error(
			'prepare-dataviews: useInstanceId() in @wordpress/dataviews/wp has changed. Update the loader, or its ids may clash with those of wp-components.'
		);
	}

	return source
		.replace(
			/\/\*# sourceMappingURL=data:application\/json;[^*]*\*\//g,
			''
		)
		.replace(
			idLine,
			() => 'const id = `dataviews-${ createId( object ) }`;'
		);
};
