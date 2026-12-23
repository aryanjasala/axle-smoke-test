const { test, expect, wpEval } = require( './utils' );

test.describe( 'backups folder', () => {
	test( 'backups are written inside the uploads folder', () => {
		const dir = wpEval( 'echo AryanX\\Axle\\SmokeTest\\Backups::dir();' );
		const uploads = wpEval( 'echo wp_get_upload_dir()["basedir"];' );
		expect( dir.startsWith( `${ uploads }/axle-smoke-test-` ) ).toBe( true );
		expect( dir ).toMatch( /\/axle-smoke-test-[A-Za-z0-9]{32}\/backups$/ );
	} );
} );
