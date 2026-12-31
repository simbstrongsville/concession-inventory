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
	wp('global $wpdb; foreach (array("items","links","batches","moves","sales") as $t) $wpdb->query("DELETE FROM ".cinv_table($t)); foreach (array("cinv_section_order","cinv_sync","cinv_dev_orders","cinv_dev_fail","cinv_dev_mails") as $o) delete_option($o); update_option("cinv_settings", array("access_token"=>"test-token","location_ids"=>array("LOC1"),"send_low"=>1)); if (!username_exists("staff")) wp_create_user("staff","staff","staff@example.com");');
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

	// Items live in wp-admin.
	const items = base + '/wp-admin/admin.php?page=cinv-items';
	const d = await ctx.newPage(); d.setDefaultTimeout(8000);
	d.on('pageerror', (e) => errs.push(e.message));
	await d.setViewportSize({ width: 1200, height: 850 });
	const dshot = (n) => d.screenshot({ path: `${shots}/${n}.png`, fullPage: true });
	const line = (n) => d.locator('.cinv-row', { has: d.locator('.name', { hasText: n }) });
	await d.goto(items); await d.click('text=Add from Square');
	await dshot('admin-square');
	for (const n of ['Water', 'Coke : Regular', 'Airheads', 'Twix']) await d.locator('label', { hasText: n }).click();
	await d.click('#submit'); await d.waitForSelector('.notice-success');
	ok('four items added, "(3 for $1)" dropped from the name', await d.locator('.cinv-row .name').count() === 4 && await d.locator('.cinv-row .name', { hasText: /^Airheads$/ }).count() === 1);
	ok('Airheads use 3 per sale', (await line('Airheads').innerText()).includes('× 3'), await line('Airheads').innerText());

	await d.click('.page-title-action >> text=Add item');
	const list = [
		{ name: 'Hot dogs', cat: 'Food', size: 48, low: 1, lowCases: true, hand: 158, ties: ['HOTDOG', 'VOLDOG'] },
		{ name: 'Hot dog buns', cat: 'Food', size: 96, low: 60, hand: 160, ties: ['HOTDOG', 'VOLDOG'] },
		{ name: 'Nacho cheese', cat: 'Food', unit: 'bag', low: 2, hand: 5 },
		{ name: 'Popcorn kernels', cat: 'Food', size: 2, unit: 'bag', low: 3, hand: 8 },
		{ name: 'Food trays', cat: 'Supplies', size: 250, low: 100, hand: 430, ties: ['NACHO'] },
		{ name: 'Popcorn boxes', cat: 'Supplies', size: 100, low: 100, hand: 340, ties: ['POP'] },
		{ name: 'Napkins', cat: 'Supplies', unit: 'pack', low: 4, hand: 9 }
	];
	for (const f of list) {
		await d.fill('#cinv-name', f.name); await d.fill('#cinv-cat', f.cat);
		if (f.size) await d.fill('#cinv-case', String(f.size));
		if (f.unit) await d.fill('#cinv-unit', f.unit);
		await d.fill('#cinv-low', String(f.low)); if (f.lowCases) await d.selectOption('[name=low_unit]', 'case');
		await d.fill('#cinv-hand', String(f.hand));
		for (const [n, t] of (f.ties || []).entries()) { if (n) await d.click('#cinv-tie-more'); await d.locator('.cinv-tie select').last().selectOption(t); }
		await d.click('[name=another]'); await d.waitForSelector('.notice-success');
	}
	ok('add another keeps the section', await d.inputValue('#cinv-cat') === 'Supplies');
	await d.locator('.cinv-tie select').selectOption('AIR');
	ok('3 for $1 fills in 3', await d.inputValue('.cinv-tie input') === '3');
	for (const [n, size, low] of [['Water', 24, 48], ['Coke', 24, 24], ['Airheads', 90, 90], ['Twix', 36, 12]]) {
		await d.goto(items); await line(n).locator('.name').click();
		await d.fill('#cinv-case', String(size)); await d.fill('#cinv-low', String(low));
		await d.click('[name=save]'); await d.waitForSelector('.notice-success');
	}
	ok('ties survive an edit', (await line('Airheads').innerText()).includes('× 3'), await line('Airheads').innerText());
	await line('Hot dogs').locator('.name').click();
	ok('no unit: says singles', (await d.textContent('[name=low_unit] option')) === 'singles' && (await d.textContent('.cinv-tie label')).replace(/\s+/g, ' ').trim() === 'uses per sale');
	await d.fill('#cinv-unit', 'bag'); await d.fill('.cinv-tie input', '0.1');
	ok('names the unit', (await d.textContent('.cinv-tie label')).replace(/\s+/g, ' ').trim() === 'uses bag per sale' && (await d.textContent('[name=low_unit] option')) === 'bags');
	await dshot('admin-unit');
	await d.fill('.cinv-tie input', '2');
	ok('plural over one', (await d.textContent('.cinv-per-unit')) === 'bags');
	await d.click('#cinv-tie-more');
	ok('new line names it too', (await d.locator('.cinv-per-unit').last().textContent()) === 'bag');
	await d.reload();
	ok('low level reopens in cases', await d.inputValue('#cinv-low') === '1' && await d.inputValue('[name=low_unit]') === 'case');
	ok('two Square products tied', await d.locator('.cinv-tie').count() === 3);
	await dshot('admin-edit');
	await d.setViewportSize({ width: 390, height: 844 }); await dshot('admin-edit-phone');
	await d.setViewportSize({ width: 1200, height: 850 });
	await p.reload(); await p.waitForSelector('.tabs');
	ok('all eleven show on the phone', await p.locator('li[data-name]').count() === 11);
	ok('nothing to add or edit on the phone', !/Add item|Add from Square|Move sections|removed items/.test(await text('main')) && await p.locator('li[data-name] button').count() === 0, await text('main'));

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
	await d.goto(items);
	const drag = async (from, to) => {
		const a = await from.boundingBox(), z = await to.boundingBox();
		await d.mouse.move(a.x + a.width / 2, a.y + a.height / 2); await d.mouse.down();
		await d.mouse.move(a.x + a.width / 2, a.y - 10, { steps: 4 });
		await d.mouse.move(z.x + a.width / 2, z.y + 3, { steps: 12 });
		if (drag.shot) { await dshot(drag.shot); drag.shot = ''; }
		await d.mouse.up();
		await d.waitForFunction(() => document.getElementById('cinv-status').textContent === 'Order saved.');
	};
	const sec = (n) => d.locator(`.cinv-section[data-section=${n}] > header`);
	drag.shot = 'admin-dragging';
	await drag(line('Popcorn kernels').locator('.cinv-handle'), line('Hot dog buns'));
	const inFood = () => d.locator('.cinv-section[data-section=Food] .name').allInnerTexts();
	ok('item dragged to the top of its section', (await inFood()).join() === 'Popcorn kernels,Hot dog buns,Hot dogs,Nacho cheese', await inFood());
	await drag(sec('Drinks').locator('.cinv-handle'), sec('Candy'));
	await sec('Food').locator('.cinv-handle').press('ArrowDown');
	await d.waitForTimeout(600);
	await d.reload();
	const secs = () => d.locator('.cinv-section h2').allInnerTexts();
	ok('sections dragged, and moved with the arrow keys', (await secs()).join() === 'Drinks,Candy,Supplies,Food', await secs());
	ok('item order kept after a reload', (await inFood())[0] === 'Popcorn kernels', await inFood());
	await dshot('admin-items');
	await d.setViewportSize({ width: 390, height: 844 }); await dshot('admin-items-phone'); await d.setViewportSize({ width: 1200, height: 850 });
	await p.reload(); await p.waitForSelector('.tabs');
	ok('phone follows the item order', (await p.locator('li[data-name] .name').allInnerTexts()).indexOf('Popcorn kernels') < (await p.locator('li[data-name] .name').allInnerTexts()).indexOf('Hot dogs'));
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
	const chips = await row('Popcorn kernels').innerText();
	ok('case size under the name, boxes named Cases and Bags', /Popcorn kernels\s+2 per case/.test(chips) && /Cases\s+Bags/.test(chips) && !chips.includes('Expected'), chips);
	ok('blank Counted by says Singles', /Cases\s+Singles/.test(await row('Water').innerText()));
	ok('no expectations or gaps while typing', !/xpected|short|used|Matches/.test(await text('main')), await text('main'));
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
	ok('count saved and emailed', res.includes('emailed to admin@example.com') && res.includes('9 short') && res.includes('3 packs used') && res.includes('Counted 59 (2 cases + 11), expected 64 (2 cases + 16)'), res);
	await p.waitForTimeout(300); await shot('count-saved');
	await p.click('.btns >> text=Done');
	ok('one email', wp('echo count(get_option("cinv_dev_mails"));') === '1');
	require('fs').writeFileSync(`${shots}/email.html`, wp('echo get_option("cinv_dev_mails")[0]["message"];'));
	await tab('count');
	ok('boxes empty again', await box('Hot dogs', 's').inputValue() === '');
	await tab('reorder'); await shot('reorder');
	ok('no WordPress link on reorder', await p.locator('main a').count() === 0);
	wp('delete_option("cinv_dev_mails"); $s=cinv_settings(); $s["send_low"]=0; update_option("cinv_settings",$s);');
	await p.click('text=Email this list to me'); await p.waitForSelector('#toast.on');
	ok('says where it went', (await text('#toast')).includes('emailed to admin@example.com'), await text('#toast'));
	ok('list emailed with the automatic email off', wp('$m=get_option("cinv_dev_mails"); echo count($m)." ".json_encode($m[0]["to"])." ".(strpos($m[0]["message"],"Hot dogs")?"dogs":"");') === '1 "admin@example.com" dogs', wp('echo json_encode(get_option("cinv_dev_mails"));'));
	wp('$s=cinv_settings(); $s["send_low"]=1; update_option("cinv_settings",$s);');
	ok('reorder lists hot dogs', (await text('main')).includes('39 left'), await text('main'));
	await tab('history'); await p.waitForSelector('[data-act=batch]'); await shot('history');
	await p.locator('[data-act=batch]').first().click(); await p.waitForSelector('.sheet');
	ok('history shows sold', (await text('.sheet')).includes('110 sold'), await text('.sheet'));
	await p.click('text=Undo this count'); await p.click('.btns >> text=Undo it'); await p.waitForSelector('.sheet', { state: 'detached' });
	await tab('stock');
	ok('undo puts hot dogs back', (await row('Hot dogs').innerText()).includes('1 case'));
	await d.goto(items); await line('Twix').locator('.gone').click(); await d.waitForSelector('.notice-success');
	ok('removed', await line('Twix').count() === 0);
	await d.click('text=Removed items'); await d.click('text=Bring back'); await d.waitForSelector('.notice-success');
	ok('brought back', await line('Twix').count() === 1);
	wp('update_option("cinv_dev_fail","1"); $s=get_option("cinv_sync"); $s["at"]=0; update_option("cinv_sync",$s);');
	await p.reload(); await p.waitForSelector('.warn');
	ok('warns when Square is down', (await text('.warn')).includes('could not be read'));
	wp('delete_option("cinv_dev_fail");');
	await p.reload(); await p.waitForSelector('.tabs');
	const wide = await p.evaluate(() => document.documentElement.scrollWidth);
	ok('no sideways scroll on a phone', wide <= 390, wide);

	await d.goto(base + '/concession-inventory/'); await d.waitForSelector('.tabs'); await d.screenshot({ path: `${shots}/stock-desktop.png` });
	await d.goto(base + '/wp-admin/admin.php?page=cinv-settings'); await d.screenshot({ path: `${shots}/settings.png`, fullPage: true });
	await d.uncheck('[name=send_low]'); await d.click('#submit'); await d.waitForSelector('.notice-success');
	ok('email box switches it off', wp('echo cinv_settings()["send_low"];') === '0' && !(await d.isChecked('[name=send_low]')));
	await d.check('[name=send_low]'); await d.click('#submit'); await d.waitForSelector('.notice-success');
	ok('and on again', wp('echo cinv_settings()["send_low"];') === '1');
	ok('token survives an empty box', wp('echo cinv_settings()["access_token"];') === 'test-token');
	await d.goto(base + '/wp-admin/admin.php?page=cinv'); ok('menu link opens the page', d.url().includes('/concession-inventory/'), d.url());
	ok('forged save refused', (await ctx.request.post(base + '/wp-admin/admin-post.php', { form: { action: 'cinv_item_save', name: 'x' } })).status() === 403);
	const c2 = await b.newContext(); const s = await c2.newPage();
	await s.goto(base + '/wp-login.php'); await s.fill('#user_login', 'staff'); await s.fill('#user_pass', 'staff'); await s.click('#wp-submit'); await s.waitForLoadState();
	ok('other users cannot open Items', (await s.goto(items)).status() === 403);
	ok('other users are refused', (await s.goto(base + '/concession-inventory/')).status() === 403);
	ok('no script errors', !errs.length, errs);
	await b.close();
	console.log(fails ? fails + ' FAILED' : 'ALL PASS');
	process.exit(fails ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
