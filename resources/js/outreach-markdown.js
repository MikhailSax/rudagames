import { Lexer } from 'marked'
import warningPattern from './outreach-markdown-pattern.json'

export const literalMark = 'outreachLiteral'
const warning = new RegExp(warningPattern, 'giu')
const escapeText = text => text.replace(/[!"#$%&'()*+,\-./:;<=>?@[\\\]^_`|~]/g, '\\$&')
const markOrder = ['link', 'bold', 'italic', 'underline', 'strike', literalMark]

export function markdownWarning(text) {
    for (const match of text.matchAll(warning)) {
        if (match[1] !== undefined) return match
    }
}

export function isPublicLink(href) {
    if (!/^https?:\/\//i.test(href) || href.length > 2048 || /[\s\\\x00-\x1f]|^https?:\/\/[^/?#]*@/iu.test(href)) return false
    try {
        const url = new URL(href)
        const host = url.hostname.replace(/\.$/, '')
        const ip = /^\d+\.\d+\.\d+\.\d+$/.test(host) ? host.split('.').map(Number) : null
        let path = url.pathname
        for (let i = 0; i < 2; i++) path = path.replace(/%([a-f0-9]{2})/gi, (_, hex) => String.fromCharCode(parseInt(hex, 16)))
        return !url.username && !url.password
            && !/(?:^|\/)admin(?:\/|$)|[\\\x00-\x1f]/i.test(path)
            && !/(?:^|\.)(?:localhost|local|internal|intranet|lan|home|test|invalid|example)$/i.test(host)
            && (host.includes('.') || host.startsWith('['))
            && !/^\[(?:::|f[cd]|fe[89ab]|ff|2001:db8)/i.test(host)
            && !(ip && (ip[0] === 0 || ip[0] === 10 || ip[0] === 127 || ip[0] >= 224
                || ip[0] === 100 && ip[1] >= 64 && ip[1] <= 127 || ip[0] === 169 && ip[1] === 254
                || ip[0] === 172 && ip[1] >= 16 && ip[1] <= 31 || ip[0] === 192 && (ip[1] === 168 || ip[1] === 0)
                || ip[0] === 198 && (ip[1] === 18 || ip[1] === 19 || ip[1] === 51 && ip[2] === 100)
                || ip[0] === 203 && ip[1] === 0 && ip[2] === 113))
    } catch {
        return false
    }
}

function textNode(text, marks) {
    return { type: 'text', text, ...(marks.length ? { marks } : {}) }
}

function linkInside(tokens) {
    return tokens.some(token => token.type === 'link' && token.raw.startsWith('[') || linkInside(token.tokens ?? []))
}

function readInline(tokens, marks, output) {
    const raw = value => output.push(textNode(value, marks))
    for (let i = 0; i < tokens.length; i++) {
        const token = tokens[i]
        if (token.type === 'html') {
            const tag = /^<([a-z][\w:-]*)\b/i.exec(token.raw)?.[1].toLowerCase()
            const end = tag && tokens.findIndex((next, index) => index > i && next.raw.toLowerCase() === '</' + tag + '>')
            if (end > i) {
                if (token.raw.toLowerCase() === '<u>') {
                    readInline(tokens.slice(i + 1, end), [...marks, { type: 'underline' }], output)
                } else {
                    raw(tokens.slice(i, end + 1).map(next => next.raw).join(''))
                }
                i = end
            } else {
                raw(token.raw)
            }
            continue
        }
        const style = { strong: 'bold', em: 'italic', del: 'strike' }[token.type]
        if (style && (token.raw.startsWith('*') || token.raw.startsWith('~~'))) {
            readInline(token.tokens, [...marks, { type: style }], output)
        } else if (token.type === 'link' && token.raw.startsWith('[') && token.title == null
            && isPublicLink(token.href) && !linkInside(token.tokens)) {
            readInline(token.tokens, [...marks, { type: 'link', attrs: { href: token.href } }], output)
        } else if (token.type === 'escape') {
            output.push(textNode(token.text, [...marks, { type: literalMark }]))
        } else {
            raw(token.raw)
        }
    }
}

function paragraph(line, literal) {
    const content = []
    if (line && literal) content.push(textNode(line, [{ type: literalMark, attrs: { confirmed: true } }]))
    if (line && !literal) {
        const tokens = Lexer.lexInline(line)
        // Keep the address visible when an orphaned delimiter precedes a link.
        if (tokens.some((token, i) => token.type === 'text' && /(?:\*\*|~~|(?:^|\s)\*)$/.test(token.raw)
            && tokens[i + 1]?.type === 'link' && tokens[i + 1].raw.startsWith('['))) {
            content.push(textNode(line, []))
        } else {
            readInline(tokens, [], content)
        }
    }
    return { type: 'paragraph', ...(content.length ? { content } : {}) }
}

export function parseMarkdown(source, { literal = false } = {}) {
    let fence
    let htmlEnd
    const content = source.split(/\r\n?|\n/).map(line => {
        if (literal) return paragraph(line, true)
        const delimiter = /^ {0,3}(`{3,}|~{3,})/.exec(line)?.[1]
        const openingHtml = /^\s*<(script|style|pre|textarea)(?=[\s>])|^\s*(<!--)/i.exec(line)
        if (!htmlEnd && openingHtml) htmlEnd = openingHtml[2] ? '-->' : '</' + openingHtml[1].toLowerCase() + '>'
        if (htmlEnd) {
            if (line.toLowerCase().includes(htmlEnd)) htmlEnd = null
            return { type: 'paragraph', content: line ? [textNode(line, [])] : [] }
        }
        if (fence || delimiter || /^ {0,3}(?:#{1,6}\s|>\s|[-+*]\s+\[)/.test(line)) {
            if (delimiter && !fence) fence = delimiter
            else if (delimiter && delimiter.startsWith(fence) && line.trim() === delimiter) fence = null
            return { type: 'paragraph', content: line ? [textNode(line, [])] : [] }
        }
        return paragraph(line, false)
    })
    return { type: 'doc', content }
}

export function hasFormatting(doc) {
    return doc.content.some(p => p.content?.some(node => node.marks?.length))
}

function delimiter(mark, opening) {
    if (mark.type === 'link') {
        const href = mark.attrs.href
        return opening ? '[' : '](' + (/[()]/.test(href) ? '<' + href + '>' : href) + ')'
    }
    if (mark.type === 'underline') return opening ? '<u>' : '</u>'
    return { bold: '**', italic: '*', strike: '~~' }[mark.type]
}

export function serializeMarkdown(doc) {
    return doc.content.map(paragraph => {
        const nodes = paragraph.content ?? []
        const orders = []
        const nextRunEnd = new Map()
        const markKey = mark => mark.type === 'link' ? mark.attrs.href : mark.type
        for (let i = nodes.length - 1; i >= 0; i--) {
            const marks = (nodes[i].marks ?? []).filter(mark => mark.type !== literalMark && nodes[i].type === 'text')
            const keys = new Set(marks.map(markKey))
            for (const key of nextRunEnd.keys()) if (!keys.has(key)) nextRunEnd.delete(key)
            for (const key of keys) if (!nextRunEnd.has(key)) nextRunEnd.set(key, i)
            orders[i] = marks.sort((a, b) => nextRunEnd.get(markKey(b)) - nextRunEnd.get(markKey(a))
                || markOrder.indexOf(a.type) - markOrder.indexOf(b.type))
        }

        let line = ''
        let active = []
        const transition = (marks, text = '') => {
            const next = [...active.filter(mark => marks.some(candidate => markKey(candidate) === markKey(mark))),
                ...marks.filter(mark => !active.some(candidate => markKey(candidate) === markKey(mark)))]
            let shared = 0
            while (shared < active.length && shared < next.length && markKey(active[shared]) === markKey(next[shared])) shared++
            const trailing = shared < active.length ? /[^\S\n]+$/.exec(line)?.[0] ?? '' : ''
            if (trailing) line = line.slice(0, -trailing.length)
            for (const mark of active.slice(shared).reverse()) line += delimiter(mark, false)
            line += trailing
            const leading = shared < next.length ? /^[^\S\n]+/.exec(text)?.[0] ?? '' : ''
            line += leading
            for (const mark of next.slice(shared)) line += delimiter(mark, true)
            active = next
            return text.slice(leading.length)
        }
        for (const [index, node] of nodes.entries()) {
            if (node.type === 'hardBreak') {
                transition([])
                line += '\n'
                continue
            }
            const marks = node.marks ?? []
            const text = transition(orders[index], node.text)
            line += marks.some(mark => mark.type === literalMark) ? escapeText(text) : text
        }
        transition([])
        return line
    }).join('\n')
}
