import { spawn } from 'child_process'
import { join } from 'path'
import { homedir } from 'os'
import { StringDecoder } from 'string_decoder'
import { accessSync, chmodSync, constants, existsSync } from 'fs'
import { app } from 'electron'
import Store from 'electron-store'

const store = new Store<{ cliPath: string; phpPath: string }>()

export interface CliResult {
  stdout: string
  stderr: string
  code: number
}

/** Path to bundled PHP exe inside the installed app resources */
function bundledPhpPath(): string {
  const base = app.isPackaged
    ? process.resourcesPath
    : join(__dirname, '../../resources')
  return join(base, 'php', process.platform === 'win32' ? 'php.exe' : 'php')
}

/**
 * On macOS/Linux the bundled static PHP must be executable. Packaging normally
 * preserves the mode, but restore it if it was lost (best effort: the app
 * bundle may be read-only, in which case spawning reports the real error).
 */
function ensureExecutable(path: string): void {
  if (process.platform === 'win32') return
  try {
    accessSync(path, constants.X_OK)
  } catch {
    try {
      chmodSync(path, 0o755)
    } catch {
      // ignore — spawn will surface a clear EACCES error
    }
  }
}

/** Path to bundled PHAR inside the installed app resources */
function bundledPharPath(): string {
  const base = app.isPackaged
    ? process.resourcesPath
    : join(__dirname, '../../resources')
  return join(base, 'movez.phar')
}

export function getCliPath(): string {
  const stored = store.get('cliPath') as string | undefined
  if (stored && stored !== 'movez') return stored
  // Auto-use bundled PHAR if present
  const phar = bundledPharPath()
  if (existsSync(phar)) return phar
  return 'movez'
}

function buildSpawnArgs(cliPath: string, cliArgs: string[]): { cmd: string; cmdArgs: string[] } {
  // Symfony Console enables colours when it sees terminal env vars (e.g. WT_SESSION)
  // inherited from the user's shell, which put raw escape codes into the UI
  const args = [...cliArgs, '--no-ansi']

  // .phar files must be run through PHP
  if (cliPath.toLowerCase().endsWith('.phar')) {
    const storedPhp = store.get('phpPath') as string | undefined
    // Prefer stored, else bundled, else system php
    let phpBin = 'php'
    if (storedPhp && storedPhp !== 'php') {
      phpBin = storedPhp
    } else if (existsSync(bundledPhpPath())) {
      phpBin = bundledPhpPath()
      ensureExecutable(phpBin)
    }
    return { cmd: phpBin, cmdArgs: ['-d', 'memory_limit=512M', cliPath, ...args] }
  }
  return { cmd: cliPath, cmdArgs: args }
}

/** Extra environment for the CLI — used for secrets (MOVEZ_TOKEN) so they never appear in process lists. */
type CliEnv = Record<string, string>

// Run from the home folder: imports of sessions whose project folder isn't on this
// machine fall back to the working directory, and the app's own install folder
// (or System32, when launched from the Start menu) would be the wrong place.
function spawnOptions(env?: CliEnv) {
  return { windowsHide: true, cwd: homedir(), env: { ...process.env, ...env } }
}

export function runCli(args: string[], env?: CliEnv): Promise<CliResult> {
  return new Promise((resolve) => {
    const { cmd, cmdArgs } = buildSpawnArgs(getCliPath(), args)
    const chunks: Buffer[] = []
    const errChunks: Buffer[] = []

    const proc = spawn(cmd, cmdArgs, spawnOptions(env))

    proc.stdout.on('data', (d) => chunks.push(Buffer.from(d)))
    proc.stderr.on('data', (d) => errChunks.push(Buffer.from(d)))

    proc.on('close', (code) => {
      resolve({
        stdout: Buffer.concat(chunks).toString('utf8').trim(),
        stderr: Buffer.concat(errChunks).toString('utf8').trim(),
        code:   code ?? 1
      })
    })

    proc.on('error', (err) => {
      resolve({ stdout: '', stderr: err.message, code: 1 })
    })
  })
}

/** Why a command failed. The CLI prints its errors to stdout; stderr is for PHP itself. */
export function cliError(result: CliResult, fallback: string): string {
  return result.stderr || result.stdout || fallback
}

/** Splits output into lines. Chunks can end mid-line, or in the middle of a UTF-8 character. */
function lineReader(onLine: (line: string) => void): { push: (d: Buffer) => void; end: () => void } {
  const decoder = new StringDecoder('utf8')
  let rest = ''
  const emit = (line: string) => { if (line.trim()) onLine(line.replace(/\r$/, '')) }

  return {
    push: (d) => {
      const lines = (rest + decoder.write(d)).split('\n')
      rest = lines.pop() ?? ''
      lines.forEach(emit)
    },
    end: () => emit(rest + decoder.end())
  }
}

export function streamCli(
  args: string[],
  onData: (line: string) => void,
  onDone: (code: number) => void,
  env?: CliEnv
): void {
  const { cmd, cmdArgs } = buildSpawnArgs(getCliPath(), args)
  const proc = spawn(cmd, cmdArgs, spawnOptions(env))

  const readers = [lineReader(onData), lineReader(onData)]

  proc.stdout.on('data', readers[0].push)
  proc.stderr.on('data', readers[1].push)

  proc.on('close', (code) => {
    readers.forEach((r) => r.end())
    onDone(code ?? 1)
  })
  proc.on('error', (err) => {
    onData(`Could not start the MoveZ CLI: ${err.message}`)
    onDone(1)
  })
}
