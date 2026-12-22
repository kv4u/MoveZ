import { ipcMain, BrowserWindow } from 'electron'
import { streamCli } from '../cli'

export function registerSyncHandlers(): void {
  ipcMain.handle('sync:push', async (event, opts: {
    token: string
    server: string
    tool?: string
    project?: string
  }) => {
    // Token is passed via MOVEZ_TOKEN, never as an argument (visible in process lists)
    const args = ['sync:push', `--server=${opts.server}`]
    args.push(`--tool=${opts.tool || 'all'}`)
    if (opts.project) args.push(`--project=${opts.project}`)

    return new Promise<{ success: boolean; output: string }>((resolve) => {
      const lines: string[] = []
      const win = BrowserWindow.fromWebContents(event.sender)

      streamCli(
        args,
        (line) => {
          lines.push(line)
          win?.webContents.send('sync:log', line)
        },
        (code) => resolve({ success: code === 0, output: lines.join('\n') }),
        { MOVEZ_TOKEN: opts.token }
      )
    })
  })

  ipcMain.handle('sync:pull', async (event, opts: {
    token: string
    server: string
    tool: string
    project?: string
    fromPath?: string
    toPath?: string
    fromTool?: string
  }) => {
    const args = ['sync:pull', `--server=${opts.server}`, `--tool=${opts.tool}`]
    if (opts.fromTool) args.push(`--from-tool=${opts.fromTool}`)
    if (opts.project) args.push(`--project=${opts.project}`)
    if (opts.fromPath) args.push(`--from-path=${opts.fromPath}`)
    if (opts.toPath) args.push(`--to-path=${opts.toPath}`)

    return new Promise<{ success: boolean; output: string }>((resolve) => {
      const lines: string[] = []
      const win = BrowserWindow.fromWebContents(event.sender)

      streamCli(
        args,
        (line) => {
          lines.push(line)
          win?.webContents.send('sync:log', line)
        },
        (code) => resolve({ success: code === 0, output: lines.join('\n') }),
        { MOVEZ_TOKEN: opts.token }
      )
    })
  })
}
