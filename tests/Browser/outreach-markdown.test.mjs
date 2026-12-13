import assert from 'node:assert/strict'
import { after, before, test } from 'node:test'
import { chromium } from 'playwright-core'
import { createServer } from 'vite'

const example = 'Конец сезона уже близко! 👑\n\n'
    + '🧠 **[Мозгобойня. Классическая](https://quizuu.ru/games/101?src=post&day=8)**\n'
    + 'Семь туров, вопросы на знания и логику.\n\n'
    + '🎶 [**Королевский Туц**](https://quizuu.ru/games/102)\nФинал сезона!'

let server
let browser
before(async () => {
    server = await createServer({ configFile: false, server: { host: '127.0.0.1', port: 0 } })
    await server.listen()
    const executablePath = process.env.OUTREACH_BROWSER_EXECUTABLE
    try {
        browser = await chromium.launch({ executablePath })
    } catch (error) {
        if (executablePath || process.platform !== 'win32') throw error
        browser = await chromium.launch({ channel: 'msedge' })
    }
})

after(async () => {
    await browser?.close()
    await server?.close()
})

const blank = { type: 'doc', content: [{ type: 'paragraph' }] }
const plain = text => ({ type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text }] }] })

async function open(t, doc = blank) {
    const page = await browser.newPage()
    page.setDefaultTimeout(5000)
    t.after(() => page.close())
    await page.route('**/outreach-test', route => route.fulfill({
        contentType: 'text/html',
        body: `<!doctype html><meta charset="utf-8">
            <section id="editor"><div data-tools></div><div data-visual></div>
            <textarea hidden data-markdown></textarea><div data-markdown-status></div><div data-markdown-warnings></div></section>
            <button type="button" id="save">Сохранить</button>`,
    }))
    await page.goto(`http://127.0.0.1:${server.httpServer.address().port}/outreach-test`)
    await page.evaluate(async doc => {
        const { mount } = await import('/resources/js/outreach.js')
        window.currentDoc = doc
        document.getElementById('save').onclick = () => { window.savedDoc = window.currentDoc }
        mount(document.getElementById('editor'), {
            $set: (path, value) => { window.currentDoc = value },
            $commit: () => {},
        }, 'versions.common.0.doc', doc)
    }, doc)
    return page
}

function paste(page, source, html = '') {
    return page.locator('.tiptap').evaluate((editor, { source, html }) => {
        editor.focus()
        const clipboardData = new DataTransfer()
        clipboardData.setData('text/plain', source)
        clipboardData.setData('text/html', html)
        editor.dispatchEvent(new ClipboardEvent('paste', { clipboardData, bubbles: true, cancelable: true }))
    }, { source, html })
}

test('visual paste saves both bold links and empty lines before the preview refresh', async t => {
    const page = await open(t)
    const saved = await page.evaluate(source => {
        const editor = document.querySelector('.tiptap')
        editor.focus()
        const clipboardData = new DataTransfer()
        clipboardData.setData('text/plain', source)
        editor.dispatchEvent(new ClipboardEvent('paste', { clipboardData, bubbles: true, cancelable: true }))
        document.querySelector('#save').click()
        return window.savedDoc
    }, example)
    assert.equal(saved.content.length, 7)
    assert.equal(saved.content[1].content, undefined)
    assert.equal(saved.content[4].content, undefined)
    const links = saved.content.flatMap(p => p.content ?? []).filter(node => node.marks?.some(m => m.type === 'link'))
    assert.deepEqual(links.map(node => node.text), ['Мозгобойня. Классическая', 'Королевский Туц'])
    assert.ok(links.every(node => node.marks.some(mark => mark.type === 'bold')))
    assert.equal(links[0].marks.find(mark => mark.type === 'link').attrs.href, 'https://quizuu.ru/games/101?src=post&day=8')
    assert.equal(await page.locator('.tiptap strong a, .tiptap a strong').count(), 2)
    assert.match(await page.locator('[data-markdown-status]').innerText(), /Оформление Markdown применено/)
})

test('Markdown source preserves whitespace, escapes, nested styles and balanced addresses across mode switches', async t => {
    const page = await open(t)
    const source = example + '\n\n<u>~~*Финал*~~</u> \\*буквально\\* [Концовка](https://quizuu.ru/a(b)?x=1&y=2#fin)\n'
    await page.getByRole('button', { name: 'Markdown', exact: true }).click()
    await page.locator('[data-markdown]').fill(source)
    const parsed = await page.evaluate(() => window.currentDoc)
    for (let i = 0; i < 2; i++) {
        await page.getByRole('button', { name: 'Визуально', exact: true }).click()
        assert.equal(await page.locator('.tiptap a').count(), 3)
        assert.equal(await page.locator('.tiptap u s em, .tiptap em s u, .tiptap em u s, .tiptap s em u, .tiptap s u em, .tiptap u em s').innerText(), 'Финал')
        await page.getByRole('button', { name: 'Markdown', exact: true }).click()
        assert.equal(await page.locator('[data-markdown]').inputValue(), source)
    }
    assert.deepEqual(await page.evaluate(() => window.currentDoc), parsed)
    assert.equal(await page.locator('[data-markdown-warnings]').innerText(), '')
})

test('editing canonically serialized Markdown keeps a bold passage around a link', async t => {
    const bold = { type: 'bold' }
    const page = await open(t, {
        type: 'doc',
        content: [{ type: 'paragraph', content: [
            { type: 'text', text: 'Смотрите ', marks: [bold] },
            { type: 'text', text: 'игру', marks: [bold, { type: 'link', attrs: { href: 'https://quizuu.ru/' } }] },
            { type: 'text', text: ' сегодня', marks: [bold] },
        ] }],
    })
    await page.getByRole('button', { name: 'Markdown', exact: true }).click()
    const source = page.locator('[data-markdown]')
    await source.fill((await source.inputValue()) + '\n\nНовый абзац')
    await page.getByRole('button', { name: 'Визуально', exact: true }).click()
    assert.deepEqual(await page.locator('.tiptap p').allTextContents(), ['Смотрите игру сегодня', '', 'Новый абзац'])
    const message = (await page.evaluate(() => window.currentDoc)).content[0].content
    assert.equal(message.filter(node => node.marks?.some(mark => mark.type === 'bold')).map(node => node.text).join(''), 'Смотрите игру сегодня')
    assert.equal(await page.locator('.tiptap a').innerText(), 'игру')
})

test('replacement is one undo operation and can be reverted to literal in the same selection', async t => {
    const page = await open(t, {
        type: 'doc',
        content: [{ type: 'paragraph', content: [
            { type: 'text', text: 'Начало ', marks: [{ type: 'italic' }] },
            { type: 'text', text: 'замена' },
            { type: 'text', text: ' конец', marks: [{ type: 'underline' }] },
        ] }, { type: 'paragraph', content: [{ type: 'text', text: 'Соседний абзац' }] }],
    })
    const select = () => page.locator('.tiptap p').first().evaluate(paragraph => {
        const range = document.createRange()
        range.selectNodeContents(paragraph.childNodes[1])
        window.getSelection().removeAllRanges()
        window.getSelection().addRange(range)
    })
    const source = '**[Игра](https://quizuu.ru/games/101)**\n\nещё'
    await page.locator('.tiptap').focus()
    await select()
    await paste(page, source)
    assert.equal(await page.locator('.tiptap a').innerText(), 'Игра')
    await page.getByRole('button', { name: 'Отменить' }).click()
    assert.equal(await page.locator('.tiptap p').first().innerText(), 'Начало замена конец')
    await select()
    await paste(page, source)
    await page.locator('[data-markdown-status]').getByRole('button', { name: 'Оставить как текст' }).click()
    assert.deepEqual(await page.locator('.tiptap p').allTextContents(), ['Начало **[Игра](https://quizuu.ru/games/101)**', '', 'ещё конец', 'Соседний абзац'])
    assert.equal(await page.locator('.tiptap em').innerText(), 'Начало ')
    assert.equal(await page.locator('.tiptap u').innerText(), ' конец')
    assert.equal(await page.locator('[data-markdown-warnings]').innerText(), '')
})

test('old and typed markup wait for approval and edited literals are checked again', async t => {
    const raw = '**[Игра](https://quizuu.ru/)**'
    const page = await open(t, plain(raw))
    const warnings = page.locator('[data-markdown-warnings]')
    assert.equal(await page.locator('.tiptap a').count(), 0)
    await warnings.getByRole('button', { name: 'Применить Markdown' }).click()
    assert.equal(await page.locator('.tiptap a').innerText(), 'Игра')
    await page.getByRole('button', { name: 'Отменить' }).click()
    await warnings.getByRole('button', { name: 'Оставить как текст' }).click()
    const saved = await page.evaluate(() => window.currentDoc)
    assert.equal(await warnings.innerText(), '')

    const reopened = await open(t, saved)
    assert.equal(await reopened.locator('[data-markdown-warnings]').innerText(), '')
    await reopened.locator('.tiptap').press('Home')
    await reopened.locator('.tiptap').press('ArrowRight')
    await reopened.keyboard.insertText('x')
    await reopened.locator('[data-markdown-warnings]').getByRole('button', { name: 'Исправить' }).waitFor()
})

test('plain text is unchanged and unsafe and unsupported markup remains inert', async t => {
    const page = await open(t)
    const plainText = '2 * 3 / Кот_и_Ёж / Цена 500 ₽* / ( / https://quizuu.ru/_games_?q=**2'
    await paste(page, plainText, '<strong>HTML из буфера</strong>')
    assert.equal(await page.locator('.tiptap p').innerText(), plainText)
    assert.equal(await page.locator('[data-markdown-warnings]').innerText(), '')
    assert.equal(await page.locator('.tiptap strong,.tiptap a').count(), 0)
    const unsupported = '\n\n<script>alert(1)</script> ![фото](https://quizuu.ru/a.png)\n'
        + '[ссылка](javascript:alert(1)) [служебная](https://10.0.0.1/)\n'
        + '[внешняя [внутренняя](https://quizuu.ru/a)](https://quizuu.ru/b)\n'
        + '**[Незакрытая](https://quizuu.ru/)'
    await paste(page, unsupported)
    assert.equal(await page.locator('.tiptap script,.tiptap img,.tiptap a').count(), 0)
    assert.equal(await page.locator('.tiptap p').nth(2).innerText(), '<script>alert(1)</script> ![фото](https://quizuu.ru/a.png)')
    assert.match(await page.locator('[data-markdown-warnings]').innerText(), /\*\*\[Незакрытая\]/)
})

test('preview renders one clickable link across mixed styles using UTF-16 offsets', async t => {
    const page = await open(t)
    const markup = await page.evaluate(async () => {
        await import('/resources/js/app.js')
        const preview = document.createElement('p')
        window.outreachPreview(preview, {
            text: '🎲 Имя игры!',
            entities: [
                { type: 'text_link', url: 'https://quizuu.ru/', offset: 3, length: 8 },
                { type: 'bold', offset: 3, length: 3 },
                { type: 'italic', offset: 7, length: 4 },
            ],
        })
        return preview.innerHTML
    })
    assert.match(markup, /^🎲 <a [^>]+><strong>Имя<\/strong> <em>игры<\/em><\/a>!$/u)
})
