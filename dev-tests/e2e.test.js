/* The page on a phone, start to finish. WIPES all inventory data.
 * WP="php wp.phar --allow-root --path=<site>" node dev-tests/e2e.test.js http://localhost:8090 */
const { chromium } = require('playwright');
const { execSync } = require('child_process');
const base = process.argv[2] || 'http://localhost:8090', shots = process.env.SHOTS || '/tmp/cinv-shots';
const wp = (php) => execSync(`${process.env.WP} eval '${php}'`).toString().trim();
require('fs').mkdirSync(shots, { recursive: true });
let fails = 0;
const ok = (l, c, x) => { if (!c) fails++; console.log((c ? 'PASS ' : 'FAIL ') + l + (c ? '' : ' ' + JSON.stringify(x))); };

(async () => {
	wp('global $wpdb; foreach (array("items","links","batches","moves","sales") as $t) $wpdb->query("DELETE FROM ".cinv_table($t)); foreach (array("cinv_section_order","cinv_sync","cinv_dev_orders","cinv_dev_fail","cinv_dev_mails") as $o) delete_option($o); update_option("cinv_settings", array("access_token"=>"test-token","location_ids"=>array("LOC1"))); if (!username_exists("staff")) wp_create_user("staff","staff","staff@example.com");');
	const sell = (id, lines) => wp(`$l=array(); foreach (json_decode("${JSON.stringify(lines).replace(/"/g, '\\"')}",true) as $v=>$q) $l[]=array("uid"=>$v,"catalog_object_id"=>$v,"name"=>ucfirst(strtolower($v)),"quantity"=>(string)$q); update_option("cinv_dev_orders", array_merge((array)get_option("cinv_dev_orders",array()), array(array("id"=>"${id}","location_id"=>"LOC1","closed_at"=>gmdate("c"),"line_items"=>$l)))); $s=get_option("cinv_sync"); if ($s) { $s["at"]=0; update_option("cinv_sync",$s); }`);
	sell('old', { POP: 12 });
	const b = await chromium.launch();
	const ctx = await b.newContext({ viewport: { width: 390, height: 844 }, deviceScaleFactor: 2, hasTouch: true, isMobile: true });
	const p = await ctx.newPage(); p.setDefaultTimeout(8000);
	const errs = [];
	p.on('pageerror', (e) => errs.push(e.message));
	const shot = (n, o) => p.screenshot({ path: `${shots}/${n}.png`, ...o });
	const tab = (t) => p.click(`.tabs button[data-tab=${t}]`);
	const text = (s) => p.locator(s).innerText();
	const row = (n) => p.locator('li[data-name]', { hasText: n });

	ok('REST is closed to visitors', (await p.request.get(base + '/wp-json/cinv/v1/state')).status() === 401);
	await p.goto(base + '/concession-inventory/');
	ok('signed out goes to login', p.url().includes('wp-login'), p.url());
	await p.fill('#user_login', 'admin'); await p.fill('#user_pass', 'admin'); await p.click('#wp-submit');
	await p.waitForSelector('.tabs');
	ok('comes back after login', p.url().includes('/concession-inventory/'), p.url());

	await p.click('text=Add from Square');
	await p.waitForSelector('.pick');
	await shot('add-from-square');
	for (const n of ['Water', 'Coke : Regular', 'Airheads', 'Twix']) await p.locator('.pick', { hasText: n }).click();
	await p.click('text=Add ticked');
	await p.waitForSelector('li[data-name=airheads]');
	ok('four items added, "(3 for $1)" dropped from the name', await p.locator('li[data-name]').count() === 4);
	ok('popcorn suggested as untied', (await text('main')).includes('Popcorn') || (await text('main')).includes('Pop'));

	const add = async (f) => {
		await p.click('text=Add item');
		await p.fill('#f-name', f.name); await p.fill('#f-cat', f.cat);
		if (f.size) await p.fill('#f-case', String(f.size));
		if (f.unit) await p.fill('#f-unit', f.unit);
		if (f.low) { await p.fill('#f-low', String(f.low)); if (f.lowCases) await p.selectOption('#f-lowunit', 'case'); }
		if (f.hand) await p.fill('#f-hand', String(f.hand));
		for (const t of f.ties || []) { await p.waitForSelector('#f-tie'); await p.selectOption('#f-tie', t); }
		if (f.shot) await shot(f.shot);
		await p.click('.btns >> text=Save');
		await p.waitForSelector('.sheet', { state: 'detached' });
	};
	await add({ name: 'Hot dogs', cat: 'Food', size: 48, low: 1, lowCases: true, hand: 158, ties: ['HOTDOG', 'VOLDOG'], shot: 'add-item' });
	await add({ name: 'Hot dog buns', cat: 'Food', size: 96, low: 60, hand: 160, ties: ['HOTDOG', 'VOLDOG'] });
	await add({ name: 'Nacho cheese', cat: 'Food', unit: 'bag', low: 2, hand: 5 });
	await add({ name: 'Popcorn kernels', cat: 'Food', unit: 'bag', low: 3, hand: 8 });
	await add({ name: 'Food trays', cat: 'Supplies', size: 250, low: 100, hand: 430, ties: ['NACHO'] });
	await add({ name: 'Popcorn boxes', cat: 'Supplies', size: 100, low: 100, hand: 340, ties: ['POP'] });
	await add({ name: 'Napkins', cat: 'Supplies', unit: 'pack', low: 4, hand: 9 });
	await row('Hot dogs').locator('button').click();
	ok('low level reopens in cases', await p.inputValue('#f-low') === '1' && await p.inputValue('#f-lowunit') === 'case');
	ok('two Square products tied', await p.locator('.tie').count() === 2);
	await p.click('.scrim', { position: { x: 5, y: 5 } });
	for (const [n, size, low] of [['Water', 24, 48], ['Coke', 24, 24], ['Airheads', 90, 90], ['Twix', 36, 12]]) {
		await row(n).locator('button').click();
		await p.fill('#f-case', String(size)); await p.fill('#f-low', String(low));
		await p.click('.btns >> text=Save'); await p.waitForSelector('.sheet', { state: 'detached' });
	}

	await tab('receive');
	const box = (n, part) => row(n).locator(`input[data-part=${part}]`);
	for (const [n, c, s] of [['Water', 6, 0], ['Coke', 4, 0], ['Airheads', 2, 0], ['Twix', 2, 5]]) { await box(n, 'c').fill(String(c)); if (s) await box(n, 's').fill(String(s)); }
	await p.fill('#note', 'Warehouse run');
	await shot('received');
	await p.click('#savebtn'); await p.waitForSelector('.sheet');
	ok('delivery saved', /\+ 144\n6 cases/.test(await text('.sheet')), await text('.sheet'));
	await p.click('.btns >> text=Done');
	await p.waitForTimeout(1500);

	sell('g1', { WATER: 80, COKE: 41, AIR: 30, TWIX: 22 });
	sell('g2', { HOTDOG: 96, VOLDOG: 14, NACHO: 71, POP: 118 });
	await p.waitForTimeout(1200);
	await p.goto(base + '/concession-inventory/#stock'); await p.reload(); await p.waitForSelector('.tabs');
	ok('sales lowered hot dogs', (await row('Hot dogs').innerText()).includes('1 case'), await row('Hot dogs').innerText());
	ok('and are low at the level', (await row('Hot dogs').innerText()).includes('Low'));
	const amt = (await row('Water').locator('.amt').innerText()).split('\n');
	ok('total is large, cases are small', amt[0] === '64' && amt[1] === '2 cases + 16', amt);
	await shot('stock', { fullPage: true });

	const heads = () => p.locator('main h2').allInnerTexts();
	await p.click('text=Move sections');
	await p.click('[aria-label="Move Drinks up"]');
	await p.click('[aria-label="Move Food down"]');
	await shot('move-sections');
	await p.click('.btns >> text=Save'); await p.waitForSelector('.sheet', { state: 'detached' });
	const want = 'Drinks,Candy,Supplies,Food';
	ok('sections moved on Stock', (await heads()).slice(0, 4).join() === want, await heads());
	await p.evaluate(() => { document.getElementById('toast').className = ''; }); await p.waitForTimeout(300);
	await shot('stock-moved');
	for (const t of ['count', 'receive']) { await tab(t); ok('and on ' + t, (await heads()).join() === want, await heads()); }
	await p.reload(); await p.waitForSelector('.tabs');
	ok('and after a reload', (await heads()).join() === want, await heads());

	await tab('count');
	await box('Hot dogs', 's').fill('39');
	await box('buns', 's').fill('46');
	await box('Water', 'c').fill('2'); await box('Water', 's').fill('11');
	await box('Coke', 'c').fill('2'); await box('Coke', 's').fill('7');
	await box('Airheads', 's').fill('84');
	await box('cheese', 's').fill('1.5');
	await box('Napkins', 's').fill('6');
	await box('boxes', 'c').fill('2'); await box('boxes', 's').fill('15');
	ok('gap shows while typing', (await row('Hot dogs').innerText()).includes('9 short'), await row('Hot dogs').innerText());
	ok('not tied says used', (await row('Napkins').innerText()).includes('3 packs used'), await row('Napkins').innerText());
	await p.reload(); await p.waitForSelector('#savebtn');
	ok('typed numbers survive a reload', await box('Hot dogs', 's').inputValue() === '39');
	await p.fill('#note', 'Varsity basketball');
	await p.evaluate(() => window.scrollTo(0, 0));
	await shot('count');
	await p.fill('#q', 'nap');
	ok('search narrows the list', await p.locator('li[data-name]:visible').count() === 1);
	await p.fill('#q', '');
	await ctx.setOffline(true); await p.click('#savebtn'); await p.waitForSelector('#toast.on');
	ok('no wifi: says so, keeps numbers', (await text('#toast')).includes('kept') && await box('Hot dogs', 's').inputValue() === '39', await text('#toast'));
	await ctx.setOffline(false);
	await p.click('#savebtn'); await p.waitForSelector('.sheet');
	const res = await text('.sheet');
	ok('count saved and emailed', res.includes('emailed to admin@example.com') && res.includes('9 short') && res.includes('Counted 59 (2 cases + 11), expected 64 (2 cases + 16)'), res);
	await p.waitForTimeout(300); await shot('count-saved');
	await p.click('.btns >> text=Done');
	ok('one email', wp('echo count(get_option("cinv_dev_mails"));') === '1');
	require('fs').writeFileSync(`${shots}/email.html`, wp('echo get_option("cinv_dev_mails")[0]["message"];'));
	await tab('count');
	ok('boxes empty again', await box('Hot dogs', 's').inputValue() === '');
	await tab('reorder'); await shot('reorder');
	ok('reorder lists hot dogs', (await text('main')).includes('39 left'), await text('main'));
	await tab('history'); await p.waitForSelector('[data-act=batch]'); await shot('history');
	await p.locator('[data-act=batch]').first().click(); await p.waitForSelector('.sheet');
	ok('history shows sold', (await text('.sheet')).includes('110 sold'), await text('.sheet'));
	await p.click('text=Undo this count'); await p.click('.btns >> text=Undo it'); await p.waitForSelector('.sheet', { state: 'detached' });
	await tab('stock');
	ok('undo puts hot dogs back', (await row('Hot dogs').innerText()).includes('1 case'));
	await row('Twix').locator('button').click(); await p.click('[data-act=remove]');
	await p.waitForTimeout(100); await p.click('[data-act=doremove]'); await p.waitForSelector('.sheet', { state: 'detached' });
	ok('removed', await row('Twix').count() === 0);
	await p.click('text=Show removed items'); await p.click('text=Bring back'); await p.waitForSelector('li[data-name=twix]');
	ok('brought back', true);
	wp('update_option("cinv_dev_fail","1"); $s=get_option("cinv_sync"); $s["at"]=0; update_option("cinv_sync",$s);');
	await p.reload(); await p.waitForSelector('.warn');
	ok('warns when Square is down', (await text('.warn')).includes('could not be read'));
	wp('delete_option("cinv_dev_fail");');
	await p.reload(); await p.waitForSelector('.tabs');
	const wide = await p.evaluate(() => document.documentElement.scrollWidth);
	ok('no sideways scroll on a phone', wide <= 390, wide);

	const d = await ctx.newPage(); await d.setViewportSize({ width: 1200, height: 850 });
	await d.goto(base + '/concession-inventory/'); await d.waitForSelector('.tabs'); await d.screenshot({ path: `${shots}/stock-desktop.png` });
	await d.goto(base + '/wp-admin/admin.php?page=cinv-settings'); await d.screenshot({ path: `${shots}/settings.png`, fullPage: true });
	await d.click('#submit'); await d.waitForSelector('.notice-success'); ok('settings save', true);
	ok('token survives an empty box', wp('echo cinv_settings()["access_token"];') === 'test-token');
	await d.goto(base + '/wp-admin/admin.php?page=cinv'); ok('menu link opens the page', d.url().includes('/concession-inventory/'), d.url());
	const c2 = await b.newContext(); const s = await c2.newPage();
	await s.goto(base + '/wp-login.php'); await s.fill('#user_login', 'staff'); await s.fill('#user_pass', 'staff'); await s.click('#wp-submit'); await s.waitForLoadState();
	ok('other users are refused', (await s.goto(base + '/concession-inventory/')).status() === 403);
	ok('no script errors', !errs.length, errs);
	await b.close();
	console.log(fails ? fails + ' FAILED' : 'ALL PASS');
	process.exit(fails ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
