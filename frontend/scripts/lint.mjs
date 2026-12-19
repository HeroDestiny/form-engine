import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { parse, compileScript, compileTemplate } from '@vue/compiler-sfc'

const here = path.dirname(fileURLToPath(import.meta.url))
const rootDir = path.resolve(here, '..')
const srcDir = path.join(rootDir, 'src')
const testsDir = path.join(rootDir, 'tests')

function walk(dir, exts, acc = []) {
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    const full = path.join(dir, entry.name)
    if (entry.isDirectory()) {
      walk(full, exts, acc)
    } else if (exts.some(ext => entry.name.endsWith(ext))) {
      acc.push(full)
    }
  }
  return acc
}

function walkAst(node, visit) {
  if (!node || typeof node !== 'object') return
  visit(node)
  for (const child of node.children || []) walkAst(child, visit)
  for (const branch of node.branches || []) walkAst(branch, visit)
}

const errors = []
const report = (file, message) => {
  errors.push(`${path.relative(rootDir, file)}: ${message}`)
}

const srcFiles = walk(srcDir, ['.vue', '.js'])
const testFiles = walk(testsDir, ['.js'])

for (const file of srcFiles) {
  const content = fs.readFileSync(file, 'utf8')

  if (/\bdebugger\b/.test(content)) {
    report(file, 'instrução "debugger" não permitida em src/')
  }
  if (/\bconsole\.log\s*\(/.test(content)) {
    report(file, '"console.log" não permitido em src/')
  }
  if (/\b(window\.)?(alert|confirm|prompt)\s*\(/.test(content)) {
    report(file, 'diálogos nativos (alert/confirm/prompt) não permitidos; use ConfirmDialog/toast')
  }
  if (/\bv-html\b/.test(content)) {
    report(file, 'diretiva "v-html" proibida por segurança (XSS)')
  }

  if (file.endsWith('.vue')) {
    const { descriptor, errors: parseErrors } = parse(content, { filename: file })
    for (const err of parseErrors) {
      report(file, `erro de parse SFC: ${err.message}`)
    }

    if (descriptor.script || descriptor.scriptSetup) {
      try {
        compileScript(descriptor, { id: path.basename(file) })
      } catch (err) {
        report(file, `erro ao compilar <script>: ${err.message}`)
      }
    }

    if (descriptor.template) {
      const compiled = compileTemplate({
        source: descriptor.template.content,
        filename: file,
        id: path.basename(file),
      })
      for (const err of compiled.errors) {
        report(file, `erro ao compilar <template>: ${typeof err === 'string' ? err : err.message}`)
      }

      if (descriptor.template.ast) {
        walkAst(descriptor.template.ast, (node) => {
          if (node.type !== 1) return
          const props = node.props || []
          const hasVFor = props.some(p => p.type === 7 && p.name === 'for')
          const hasKey = props.some(p => (p.type === 7 && p.name === 'bind' && p.arg?.content === 'key') || (p.type === 6 && p.name === 'key'))
          if (hasVFor && !hasKey) {
            report(file, `<${node.tag}> com v-for deve declarar :key`)
          }
          if (node.tag === 'button') {
            const hasType = props.some(p => (p.type === 6 && p.name === 'type') || (p.type === 7 && p.name === 'bind' && p.arg?.content === 'type'))
            if (!hasType) {
              report(file, `<button> sem atributo explícito "type"`)
            }
          }
        })
      }
    }
  }
}

for (const file of testFiles) {
  const content = fs.readFileSync(file, 'utf8')
  if (/\bdebugger\b/.test(content)) {
    report(file, 'instrução "debugger" não permitida em tests/')
  }
}

if (errors.length > 0) {
  console.error(`Lint falhou com ${errors.length} problema(s):`)
  for (const err of errors) {
    console.error(`  - ${err}`)
  }
  process.exit(1)
}

console.log(`Lint OK (${srcFiles.length} arquivos em src/, ${testFiles.length} arquivos em tests/).`)
