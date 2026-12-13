import { Editor } from '@tiptap/core'
import StarterKit from '@tiptap/starter-kit'
import { Markdown } from '@tiptap/markdown'

export function mount(root, wire, path, doc) {
    if (!root.isConnected || root.insertText) return
    const visual = root.querySelector('[data-visual]')
    const markdown = root.querySelector('[data-markdown]')
    const toolbar = root.querySelector('[data-tools]')
    let timer
    function update() {
        clearTimeout(timer)
        wire.$set(path, editor.getJSON(), false)
        timer = setTimeout(() => { if (root.isConnected) wire.$commit() }, 420)
        root.dispatchEvent(new Event('input', { bubbles: true }))
    }
    const editor = new Editor({
        element: visual,
        extensions: [
            StarterKit.configure({
                heading: false, blockquote: false, code: false, codeBlock: false, bulletList: false,
                orderedList: false, listItem: false, horizontalRule: false, trailingNode: false,
                link: { openOnClick: false, autolink: false, linkOnPaste: false },
            }),
            Markdown.configure({ markedOptions: { breaks: true } }),
        ],
        content: doc,
        editorProps: {
            attributes: { class: 'min-h-32 outline-none whitespace-pre-wrap wrap-anywhere [&_a]:underline [&_a]:text-blue-600' },
            handlePaste(view, event) {
                if (!event.clipboardData) return false
                editor.commands.insertContent(event.clipboardData.getData('text/plain').split(/\r?\n/).map(line =>
                    ({ type: 'paragraph', content: line ? [{ type: 'text', text: line }] : [] })))
                return true
            },
        },
        onUpdate: update,
    })
    function button(label, fn, title = label) {
        const el = document.createElement('button')
        el.type = 'button'
        el.className = 'rounded bg-zinc-100 px-2 py-1 text-sm hover:bg-blue-100 dark:bg-zinc-700'
        el.textContent = label
        el.title = title
        el.onmousedown = e => e.preventDefault()
        el.onclick = fn
        toolbar.append(el)
        return el
    }
    const toggle = button('Markdown', () => {
        if (markdown.hidden) {
            markdown.value = editor.getMarkdown()
            markdown.hidden = false
            visual.hidden = true
            toggle.textContent = 'Визуально'
            markdown.focus()
        } else {
            markdown.hidden = true
            visual.hidden = false
            toggle.textContent = 'Markdown'
            editor.commands.focus()
        }
        for (const child of toolbar.children) if (child !== toggle) child.hidden = !markdown.hidden
    })
    markdown.oninput = () => {
        const cleaned = markdown.value.replace(/<(?!\/?u>)/gi, '&lt;')
        editor.commands.setContent(cleaned, { contentType: 'markdown' })
    }
    root.insertText = value => {
        if (markdown.hidden) editor.chain().focus().insertContent({ type:'text', text:value }).run()
        else {
            markdown.setRangeText(value, markdown.selectionStart, markdown.selectionEnd, 'end')
            markdown.oninput()
            markdown.focus()
        }
    }
    for (const [label, command, hint] of [
        ['Ж','toggleBold','Жирный Ctrl+B'],['К','toggleItalic','Курсив Ctrl+I'],
        ['Ч','toggleUnderline','Подчёркнутый Ctrl+U'],['S','toggleStrike','Зачёркнутый'],
        ['Очистить','unsetAllMarks','Удалить оформление'],['↶','undo','Отменить'],['↷','redo','Повторить'],
    ]) button(label, () => editor.chain().focus()[command]().run(), hint)
    button('Ссылка', () => {
        const href = prompt('Адрес HTTP(S). Пустое поле убирает ссылку', editor.getAttributes('link').href || '')
        if (href === null) return
        const chain = editor.chain().focus().extendMarkRange('link')
        if (!href) chain.unsetLink().run()
        else if (/^https?:\/\//i.test(href)) chain.setLink({ href }).run()
        else alert('Укажите ссылку HTTP(S)')
    })
    for (const icon of ['🎲','🎉','🔥','❤️']) button(icon, () => root.insertText(icon))
    const observer = new MutationObserver(() => {
        if (root.isConnected) return
        observer.disconnect()
        clearTimeout(timer)
        editor.destroy()
    })
    observer.observe(document.body, { childList: true, subtree: true })
}
