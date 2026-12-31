import { useCallback, useEffect, useState } from 'react'
import { AlertCircle, Download, FileText, RefreshCw, Trash2 } from 'lucide-react'
import { api, DEMO_MODE, type LogFileContent, type LogFileInfo } from '../services/api'

const labels: Record<string, string> = {
  'app.log': 'گزارش برنامه',
  'app.log.1': 'آرشیو گزارش برنامه',
  'php-error.log': 'خطاهای PHP',
  'php-error.log.1': 'آرشیو خطاهای PHP',
}

function formatBytes(bytes: number): string {
  if (bytes < 1024) return bytes + ' بایت'
  if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' کیلوبایت'
  return (bytes / (1024 * 1024)).toFixed(2) + ' مگابایت'
}

export default function AdminLogsPanel() {
  const [files, setFiles] = useState<LogFileInfo[]>([])
  const [selected, setSelected] = useState('app.log')
  const [entry, setEntry] = useState<LogFileContent | null>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')

  const load = useCallback(async (file = 'app.log') => {
    setBusy(true)
    setError('')
    try {
      const listing = await api.logFiles()
      setFiles(listing.files)
      const available = listing.files.find((item) => item.file === file && item.exists && item.readable)
      const nextFile = available?.file || 'app.log'
      setSelected(nextFile)
      setEntry(await api.logFile(nextFile))
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : 'دریافت گزارش‌ها ناموفق بود.')
    } finally {
      setBusy(false)
    }
  }, [])

  useEffect(() => {
    void load('app.log')
  }, [load])

  const selectFile = async (file: string) => {
    setSelected(file)
    setNotice('')
    setBusy(true)
    setError('')
    try {
      setEntry(await api.logFile(file))
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : 'خواندن فایل گزارش ناموفق بود.')
    } finally {
      setBusy(false)
    }
  }

  const clearCurrent = async () => {
    if (!entry || !['app.log', 'php-error.log'].includes(entry.file)) return
    if (!window.confirm('فایل «' + labels[entry.file] + '» پاک شود؟ این عملیات قابل بازگشت نیست.')) return
    setBusy(true)
    setError('')
    setNotice('')
    try {
      await api.clearLog(entry.file)
      setNotice('فایل گزارش پاک شد.')
      await load(entry.file)
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : 'پاک کردن فایل گزارش ناموفق بود.')
    } finally {
      setBusy(false)
    }
  }

  return <section className="panel-card admin-logs-panel">
    <div className="panel-heading">
      <div><h2>گزارش‌های برنامه</h2><p>گزارش‌ها روی همین هاست ذخیره می‌شوند و فقط مدیر واردشده به آن‌ها دسترسی دارد.</p></div>
      <button className="btn btn-light btn-small" onClick={() => void load(selected)} disabled={busy}><RefreshCw size={14}/> تازه‌سازی</button>
    </div>
    <div className="logs-file-list">
      {files.map((file) => <button key={file.file} className={'logs-file-button ' + (selected === file.file ? 'active' : '')} onClick={() => void selectFile(file.file)} disabled={!file.exists || !file.readable || busy}>
        <FileText size={16}/>
        <span><strong>{labels[file.file] || file.file}</strong><small>{file.exists ? formatBytes(file.size) : 'هنوز ایجاد نشده'}</small></span>
        {selected === file.file && <i/>}
      </button>)}
    </div>
    {error && <div className="error-box logs-feedback"><AlertCircle size={15}/>{error}</div>}
    {notice && <div className="success-box logs-feedback">{notice}</div>}
    {entry && <>
      <div className="logs-toolbar">
        <div><strong>{labels[entry.file] || entry.file}</strong><small>{formatBytes(entry.size)} · {entry.modified_at ? new Date(entry.modified_at * 1000).toLocaleString('fa-IR') : 'بدون تاریخ'}</small></div>
        <div className="logs-actions">
          {!DEMO_MODE && <a className="btn btn-light btn-small" href={api.logDownloadUrl(entry.file)}><Download size={14}/> دریافت فایل</a>}
          {['app.log', 'php-error.log'].includes(entry.file) && <button className="btn btn-light btn-small logs-clear-button" onClick={() => void clearCurrent()} disabled={busy}><Trash2 size={14}/> پاک‌سازی</button>}
        </div>
      </div>
      <pre className="logs-content" dir="ltr">{busy ? 'در حال دریافت گزارش...' : entry.content || 'گزارشی در این فایل ثبت نشده است.'}</pre>
      <p className="logs-footnote">{DEMO_MODE ? 'این گزارش نمونه است و به فایل‌های لاگ واقعی یا سرور متصل نیست.' : 'حداکثر ۳۰۰ سطر پایانی نمایش داده می‌شود. فایل اصلی برای دانلود کامل در دسترس است. فایل‌ها پس از رسیدن به ۵ مگابایت به‌صورت خودکار آرشیو می‌شوند.'}</p>
    </>}
  </section>
}
