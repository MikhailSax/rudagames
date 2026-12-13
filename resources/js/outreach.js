import { Editor, Mark } from '@tiptap/core'
import { closeHistory, isHistoryTransaction } from '@tiptap/pm/history'
import { Slice } from '@tiptap/pm/model'
import { Plugin, TextSelection } from '@tiptap/pm/state'
import StarterKit from '@tiptap/starter-kit'
import { hasFormatting, isPublicLink, literalMark, markdownWarning, parseMarkdown, serializeMarkdown } from './outreach-markdown'

const intentional = 'outreachIntentionalEdit'

const Literal = Mark.create({
    name: literalMark,
    inclusive: false,
    addAttributes: () => ({ confirmed: { default: false, rendered: false } }),
    renderHTML: () => ['span', { 'data-outreach-literal': '' }, 0],
    addProseMirrorPlugins() {
        return [new Plugin({
            appendTransaction(transactions, before, after) {
                if (!transactions.some(tr => tr.docChanged)
                    || transactions.some(tr => tr.getMeta(intentional) || isHistoryTransaction(tr))) return

                const start = before.doc.content.findDiffStart(after.doc.content)
                if (start == null) return
                const { a, b } = before.doc.content.findDiffEnd(after.doc.content)
                const oldEnd = Math.max(start, a)
                const newEnd = Math.max(start, b + Math.max(0, start - a))
                const mark = after.schema.marks[literalMark]
                const tr = after.tr
                before.doc.descendants((node, pos) => {
                    if (!node.isText || !mark.isInSet(node.marks)?.attrs.confirmed) return
                    const end = pos + node.nodeSize
                    if (end <= start || pos >= oldEnd) return
                    tr.removeMark(Math.min(pos, start), Math.max(newEnd, end + newEnd - oldEnd), mark)
                })
                return tr.steps.length ? tr : null
            },
        })]
    },
})

function warningRanges(doc) {
    const ranges = []
    let current
    doc.descendants((node, pos) => {
        if (node.isText && !node.marks.some(mark => mark.type.name === literalMark)) {
            if (current?.to === pos && node.marks.length === current.marks.length
                && node.marks.every((mark, i) => mark.eq(current.marks[i]))) {
                current.to += node.nodeSize
                current.text += node.text
            } else {
                current = { from: pos, to: pos + node.nodeSize, text: node.text, marks: node.marks }
                ranges.push(current)
            }
        } else {
            current = null
        }
    })
    return ranges.flatMap(range => {
        const match = markdownWarning(range.text)
        if (!match) return []
        const start = Math.max(0, match.index - 30)
        const end = start + 140
        return [{ ...range, snippet: (start ? '…' : '') + range.text.slice(start, end) + (end < range.text.length ? '…' : '') }]
    })
}

export function mount(root, wire, path, doc) {
    if (!root.isConnected || root.insertText) return
    const visual = root.querySelector('[data-visual]')
    const markdown = root.querySelector('[data-markdown]')
    const toolbar = root.querySelector('[data-tools]')
    const status = root.querySelector('[data-markdown-status]')
    const warnings = root.querySelector('[data-markdown-warnings]')
    let timer
    let paste
    let sourceDoc

    function update({ editor }) {
        clearTimeout(timer)
        // Livewire includes this value even when an action runs before the preview refresh.
        wire.$set(path, editor.getJSON(), false)
        timer = setTimeout(() => {
            if (!root.isConnected) return
            renderNotices()
            wire.$commit()
        }, 350)
        root.dispatchEvent(new Event('input', { bubbles: true }))
    }

    function replace(tr, json) {
        const content = tr.doc.type.schema.nodeFromJSON(json).content
        return tr.replaceSelection(Slice.maxOpen(content)).scrollIntoView()
    }

    const editor = new Editor({
        element: visual,
        extensions: [
            StarterKit.configure({
                heading: false, blockquote: false, code: false, codeBlock: false, bulletList: false,
                orderedList: false, listItem: false, horizontalRule: false, trailingNode: false,
                link: { openOnClick: false, autolink: false, linkOnPaste: false, isAllowedUri: isPublicLink },
            }),
            Literal,
        ],
        enableInputRules: false,
        enablePasteRules: false,
        content: doc,
        editorProps: {
            attributes: { class: 'min-h-32 outline-none whitespace-pre-wrap wrap-anywhere [&_a]:underline [&_a]:text-blue-600' },
            handlePaste(view, event) {
                if (!event.clipboardData) return false
                event.preventDefault()
                const source = event.clipboardData.getData('text/plain')
                if (!source) return true

                const parsed = parseMarkdown(source)
                const formatted = hasFormatting(parsed)
                const { from, to } = view.state.selection
                const tr = replace(closeHistory(view.state.tr).setMeta(intentional, true), parsed)
                view.dispatch(tr)
                view.dispatch(closeHistory(view.state.tr))
                const start = tr.mapping.map(from, -1)
                const end = tr.mapping.map(to, 1)
                paste = formatted && end > start ? { source, from: start, to: end, slice: view.state.doc.slice(start, end) } : null
                renderNotices()
                return true
            },
        },
        onUpdate: update,
        onBlur: () => renderNotices(),
        onTransaction({ transaction: tr, editor }) {
            if (!paste || !tr.docChanged) return
            const from = tr.mapping.map(paste.from, 1)
            const to = tr.mapping.map(paste.to, -1)
            paste = from < to && paste.slice.eq(editor.state.doc.slice(from, to)) ? { ...paste, from, to } : null
            renderNotices()
        },
    })

    function button(container, label, fn, title = label) {
        const el = document.createElement('button')
        el.type = 'button'
        el.className = 'rounded bg-zinc-100 px-2 py-1 text-sm hover:bg-blue-100 dark:bg-zinc-700'
        el.textContent = label
        el.title = title
        if (title !== label) el.setAttribute('aria-label', title)
        el.onmousedown = e => e.preventDefault()
        el.onclick = fn
        container.append(el)
        return el
    }

    function changeRange(range, parsed) {
        const tr = closeHistory(editor.state.tr).setMeta(intentional, true)
        tr.setSelection(TextSelection.create(tr.doc, range.from, range.to))
        editor.view.dispatch(replace(tr, parsed))
        if (!markdown.hidden) syncSource()
        else editor.commands.focus()
        renderNotices()
    }

    function renderNotices() {
        status.replaceChildren()
        warnings.replaceChildren()
        if (paste) {
            status.append('Оформление Markdown применено ')
            button(status, 'Оставить как текст', () => {
                const range = paste
                paste = null
                changeRange(range, parseMarkdown(range.source, { literal: true }))
            })
        }
        for (const range of warningRanges(editor.state.doc)) {
            const row = document.createElement('div')
            row.className = 'flex flex-wrap items-center gap-2'
            row.append('Проверьте Markdown · ' + range.snippet)
            const action = (label, run) => button(row, label, () => {
                if (warningRanges(editor.state.doc).some(current => current.from === range.from && current.to === range.to && current.text === range.text)) run()
                else renderNotices()
            })
            action('Исправить', () => {
                if (!markdown.hidden) markdown.focus()
                else editor.chain().setTextSelection({ from: range.from, to: range.to }).focus().run()
            })
            const parsed = parseMarkdown(range.text)
            if (hasFormatting(parsed)) {
                action('Применить Markdown', () => {
                    for (const p of parsed.content) {
                        for (const node of p.content ?? []) {
                            const marks = [...range.marks.map(mark => mark.toJSON()), ...(node.marks ?? [])]
                            node.marks = [...new Map(marks.map(mark => [mark.type, mark])).values()]
                        }
                    }
                    changeRange(range, parsed)
                })
            }
            action('Оставить как текст', () => {
                const tr = closeHistory(editor.state.tr).setMeta(intentional, true)
                tr.addMark(range.from, range.to, editor.schema.marks[literalMark].create({ confirmed: true }))
                editor.view.dispatch(tr)
                if (!markdown.hidden) syncSource()
                renderNotices()
            })
            warnings.append(row)
        }
    }

    function syncSource() {
        if (sourceDoc !== editor.state.doc) markdown.value = serializeMarkdown(editor.getJSON())
        sourceDoc = editor.state.doc
    }

    const toggle = button(toolbar, 'Markdown', () => {
        if (markdown.hidden) {
            syncSource()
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
        const fresh = editor.schema.nodeFromJSON(parseMarkdown(markdown.value))
        if (!editor.state.doc.eq(fresh)) {
            const tr = editor.state.tr.setMeta(intentional, true)
            editor.view.dispatch(tr.replaceWith(0, tr.doc.content.size, fresh.content))
        }
        sourceDoc = editor.state.doc
        renderNotices()
    }

    root.insertText = value => {
        if (markdown.hidden) editor.chain().focus().insertContent({ type: 'text', text: value }).run()
        else {
            markdown.setRangeText(value, markdown.selectionStart, markdown.selectionEnd, 'end')
            markdown.oninput()
            markdown.focus()
        }
    }
    for (const [label, command, hint] of [
        ['Ж', 'toggleBold', 'Жирный Ctrl+B'], ['К', 'toggleItalic', 'Курсив Ctrl+I'],
        ['Ч', 'toggleUnderline', 'Подчёркнутый Ctrl+U'], ['S', 'toggleStrike', 'Зачёркнутый'],
        ['Очистить', 'unsetAllMarks', 'Удалить оформление'], ['↶', 'undo', 'Отменить'], ['↷', 'redo', 'Повторить'],
    ]) button(toolbar, label, () => {
        editor.chain().focus()[command]().run()
        renderNotices()
    }, hint)
    button(toolbar, 'Ссылка', () => {
        const href = prompt('Публичный адрес HTTP(S). Пустое поле убирает ссылку', editor.getAttributes('link').href || '')
        if (href === null) return
        const chain = editor.chain().focus().extendMarkRange('link')
        if (!href) chain.unsetLink().run()
        else if (isPublicLink(href)) chain.setLink({ href }).run()
        else alert('Укажите публичную ссылку HTTP(S)')
    })
    for (const icon of ['🎲', '🎉', '🔥', '❤️']) button(toolbar, icon, () => root.insertText(icon))
    renderNotices()

    const observer = new MutationObserver(() => {
        if (root.isConnected) return
        observer.disconnect()
        clearTimeout(timer)
        editor.destroy()
    })
    observer.observe(document.body, { childList: true, subtree: true })
}
