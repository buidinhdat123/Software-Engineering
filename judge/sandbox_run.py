#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
sandbox_run.py - bo khoi chay trung gian cho cham bai (Python, C/C++ va ca buoc bien dich).
Dat tai: judge/sandbox_run.py

Cach goi (judge.php goi, khong nguoi dung nao goi truc tiep):
    python sandbox_run.py --cwd THU_MUC --time GIAY --memory MB --procs N
                          [--stdin FILE] [--stdout FILE] [--stderr FILE]
                          [--out-limit BYTE] [--err-limit BYTE]
                          -- LENH [DOI_SO ...]

  --cwd      thu muc lam viec cua chuong trinh (cung la goc de tim LENH neu LENH la duong dan tuong doi)
  --time     gioi han thoi gian THUC (giay, co the le). Het gio thi diet chuong trinh -> status "tle"
  --memory   bo nho toi da (MB). 0 = khong gioi han
  --procs    so tien trinh toi da (ke ca chinh no). 1 = khong duoc tao tien trinh con. 0 = khong gioi han
  --stdin    file dung lam stdin (khong dung pipe nen khong the treo khi input lon)
  --stdout / --stderr   file ghi output (bi cat o --out-limit / --err-limit byte)
  --out-limit  stdout toi da (mac dinh 1048576). In nhieu hon thi diet chuong trinh -> status "ole"

Ket qua: MOT dong JSON tren stdout cua bo khoi chay:
    {"ok": true, "status": "ok|tle|mle|ole|re|error", "exit_code": 0, "time_ms": 12, "cpu_ms": 10,
     "peak_kb": 8120, "out_truncated": false, "message": ""}
  ok   : chay xong, exit code 0          tle: het gio
  mle  : vuot bo nho                      ole: in qua nhieu
  re   : exit code khac 0 (loi luc chay)  error: bo khoi chay khong chay duoc chuong trinh (xem "message")

Co che gioi han:
  - Windows: Job Object (ctypes). Gioi han bo nho (cam bo nho commit cua tung tien trinh va ca job),
    so tien trinh dang hoat dong, tu diet ca cay tien trinh khi het gio hoac dong job, khong hien hop thoai loi.
    Chuong trinh duoc tao o trang thai tam dung, gan vao job roi moi cho chay nen khong the thoat khoi gioi han.
  - Linux: setrlimit (RLIMIT_AS, RLIMIT_CPU, RLIMIT_FSIZE, RLIMIT_CORE, RLIMIT_NPROC khi procs <= 1)
    va diet ca nhom tien trinh (killpg).

LUU Y QUAN TRONG: day la gioi han TAI NGUYEN, KHONG phai co lap. Chuong trinh hoc sinh van chay voi
quyen cua tai khoan chay Apache nen van DOC duoc file tren may (vi du config/database.php) va gui duoc
ket noi mang. Muon chan cac viec do can Docker hoac tai khoan Windows it quyen (xem tai lieu cai dat).

Thu rieng (khong can web):   python sandbox_run.py --selftest
"""
import argparse
import json
import os
import subprocess
import sys
import threading
import time

IS_WIN = os.name == 'nt'

# =========================================================
# WINDOWS: JOB OBJECT
# =========================================================
if IS_WIN:
    import ctypes
    from ctypes import wintypes

    kernel32 = ctypes.WinDLL('kernel32', use_last_error=True)
    ntdll = ctypes.WinDLL('ntdll')

    JOB_OBJECT_LIMIT_ACTIVE_PROCESS = 0x00000008
    JOB_OBJECT_LIMIT_PROCESS_MEMORY = 0x00000100
    JOB_OBJECT_LIMIT_JOB_MEMORY = 0x00000200
    JOB_OBJECT_LIMIT_DIE_ON_UNHANDLED_EXCEPTION = 0x00000400
    JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE = 0x00002000
    JobObjectBasicAccountingInformation = 1
    JobObjectExtendedLimitInformation = 9
    CREATE_SUSPENDED = 0x00000004
    CREATE_NO_WINDOW = 0x08000000

    class IO_COUNTERS(ctypes.Structure):
        _fields_ = [("ReadOperationCount", ctypes.c_ulonglong),
                    ("WriteOperationCount", ctypes.c_ulonglong),
                    ("OtherOperationCount", ctypes.c_ulonglong),
                    ("ReadTransferCount", ctypes.c_ulonglong),
                    ("WriteTransferCount", ctypes.c_ulonglong),
                    ("OtherTransferCount", ctypes.c_ulonglong)]

    class JOBOBJECT_BASIC_LIMIT_INFORMATION(ctypes.Structure):
        _fields_ = [("PerProcessUserTimeLimit", wintypes.LARGE_INTEGER),
                    ("PerJobUserTimeLimit", wintypes.LARGE_INTEGER),
                    ("LimitFlags", wintypes.DWORD),
                    ("MinimumWorkingSetSize", ctypes.c_size_t),
                    ("MaximumWorkingSetSize", ctypes.c_size_t),
                    ("ActiveProcessLimit", wintypes.DWORD),
                    ("Affinity", ctypes.c_size_t),
                    ("PriorityClass", wintypes.DWORD),
                    ("SchedulingClass", wintypes.DWORD)]

    class JOBOBJECT_EXTENDED_LIMIT_INFORMATION(ctypes.Structure):
        _fields_ = [("BasicLimitInformation", JOBOBJECT_BASIC_LIMIT_INFORMATION),
                    ("IoInfo", IO_COUNTERS),
                    ("ProcessMemoryLimit", ctypes.c_size_t),
                    ("JobMemoryLimit", ctypes.c_size_t),
                    ("PeakProcessMemoryUsed", ctypes.c_size_t),
                    ("PeakJobMemoryUsed", ctypes.c_size_t)]

    class JOBOBJECT_BASIC_ACCOUNTING_INFORMATION(ctypes.Structure):
        _fields_ = [("TotalUserTime", wintypes.LARGE_INTEGER),
                    ("TotalKernelTime", wintypes.LARGE_INTEGER),
                    ("ThisPeriodTotalUserTime", wintypes.LARGE_INTEGER),
                    ("ThisPeriodTotalKernelTime", wintypes.LARGE_INTEGER),
                    ("TotalPageFaultCount", wintypes.DWORD),
                    ("TotalProcesses", wintypes.DWORD),
                    ("ActiveProcesses", wintypes.DWORD),
                    ("TotalTerminatedProcesses", wintypes.DWORD)]

    kernel32.CreateJobObjectW.argtypes = [ctypes.c_void_p, wintypes.LPCWSTR]
    kernel32.CreateJobObjectW.restype = wintypes.HANDLE
    kernel32.SetInformationJobObject.argtypes = [wintypes.HANDLE, ctypes.c_int, ctypes.c_void_p, wintypes.DWORD]
    kernel32.SetInformationJobObject.restype = wintypes.BOOL
    kernel32.QueryInformationJobObject.argtypes = [wintypes.HANDLE, ctypes.c_int, ctypes.c_void_p, wintypes.DWORD,
                                                   ctypes.POINTER(wintypes.DWORD)]
    kernel32.QueryInformationJobObject.restype = wintypes.BOOL
    kernel32.AssignProcessToJobObject.argtypes = [wintypes.HANDLE, wintypes.HANDLE]
    kernel32.AssignProcessToJobObject.restype = wintypes.BOOL
    kernel32.TerminateJobObject.argtypes = [wintypes.HANDLE, wintypes.UINT]
    kernel32.TerminateJobObject.restype = wintypes.BOOL
    kernel32.CloseHandle.argtypes = [wintypes.HANDLE]
    kernel32.CloseHandle.restype = wintypes.BOOL
    ntdll.NtResumeProcess.argtypes = [wintypes.HANDLE]
    ntdll.NtResumeProcess.restype = ctypes.c_long

    class WinJob(object):
        """Job Object: gioi han bo nho + so tien trinh, tu diet khi dong."""

        def __init__(self, memory_bytes, max_procs):
            self.h = kernel32.CreateJobObjectW(None, None)
            if not self.h:
                raise OSError('CreateJobObject loi (ma %d)' % ctypes.get_last_error())
            info = JOBOBJECT_EXTENDED_LIMIT_INFORMATION()
            flags = JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE | JOB_OBJECT_LIMIT_DIE_ON_UNHANDLED_EXCEPTION
            if memory_bytes > 0:
                flags |= JOB_OBJECT_LIMIT_PROCESS_MEMORY | JOB_OBJECT_LIMIT_JOB_MEMORY
                info.ProcessMemoryLimit = memory_bytes
                info.JobMemoryLimit = memory_bytes
            if max_procs > 0:
                flags |= JOB_OBJECT_LIMIT_ACTIVE_PROCESS
                info.BasicLimitInformation.ActiveProcessLimit = max_procs
            info.BasicLimitInformation.LimitFlags = flags
            if not kernel32.SetInformationJobObject(self.h, JobObjectExtendedLimitInformation,
                                                    ctypes.byref(info), ctypes.sizeof(info)):
                err = ctypes.get_last_error()
                self.close()
                raise OSError('SetInformationJobObject loi (ma %d)' % err)

        def assign(self, process_handle):
            if not kernel32.AssignProcessToJobObject(self.h, wintypes.HANDLE(process_handle)):
                raise OSError('AssignProcessToJobObject loi (ma %d)' % ctypes.get_last_error())

        def terminate(self):
            if self.h:
                kernel32.TerminateJobObject(self.h, 1)

        def stats(self):
            """(bo nho dinh tinh bang byte, thoi gian CPU tinh bang ms)"""
            peak, cpu_ms = 0, 0
            if not self.h:
                return peak, cpu_ms
            ext = JOBOBJECT_EXTENDED_LIMIT_INFORMATION()
            if kernel32.QueryInformationJobObject(self.h, JobObjectExtendedLimitInformation,
                                                  ctypes.byref(ext), ctypes.sizeof(ext), None):
                peak = max(int(ext.PeakProcessMemoryUsed), int(ext.PeakJobMemoryUsed))
            acc = JOBOBJECT_BASIC_ACCOUNTING_INFORMATION()
            if kernel32.QueryInformationJobObject(self.h, JobObjectBasicAccountingInformation,
                                                  ctypes.byref(acc), ctypes.sizeof(acc), None):
                cpu_ms = int((acc.TotalUserTime + acc.TotalKernelTime) // 10000)   # don vi 100ns
            return peak, cpu_ms

        def close(self):
            if self.h:
                kernel32.CloseHandle(self.h)    # KILL_ON_JOB_CLOSE: dong job la diet moi tien trinh con sot
                self.h = None


# =========================================================
# DOC OUTPUT BANG LUONG (khong dung file tam, khong the treo vi pipe day)
# =========================================================
class Capture(threading.Thread):
    """Doc mot pipe cho den het, chi giu toi da `limit` byte dau; vuot qua thi danh dau `over`."""

    def __init__(self, stream, limit):
        threading.Thread.__init__(self)
        self.daemon = True
        self.stream = stream
        self.limit = limit
        self.buf = bytearray()
        self.over = False

    def run(self):
        fd = self.stream.fileno()
        try:
            while True:
                chunk = os.read(fd, 65536)
                if not chunk:
                    break
                room = self.limit - len(self.buf)
                if room > 0:
                    self.buf += chunk[:room]
                if len(chunk) > max(room, 0):
                    self.over = True          # in vuot gioi han (van doc tiep de pipe khong bi day)
        except (OSError, ValueError):
            pass


# Ma thoat cua Windows khi khong cap phat duoc bo nho
WIN_MEMORY_EXIT_CODES = (0xC0000017, 0xC000012D, 0xC0000018)


def run_once(cmd, cwd, time_s, mem_mb, procs, out_limit, err_limit, stdin_path=None):
    """Chay `cmd` mot lan duoi gioi han. Tra ve (ket_qua_dict, stdout_bytes, stderr_bytes)."""
    res = {'ok': True, 'status': 'ok', 'exit_code': None, 'time_ms': 0, 'cpu_ms': 0,
           'peak_kb': 0, 'out_truncated': False, 'message': ''}
    cwd = os.path.abspath(cwd)

    # LENH tuong doi (vi du "main.exe") -> tim trong thu muc lam viec (CreateProcess khong tim o cwd cua tien trinh con)
    exe = cmd[0]
    if not os.path.isabs(exe):
        cand = os.path.join(cwd, exe)
        if os.path.isfile(cand):
            cmd = [os.path.abspath(cand)] + list(cmd[1:])

    env = dict(os.environ)
    env['TEMP'] = env['TMP'] = env['TMPDIR'] = cwd            # file tam cua chuong trinh nam trong thu muc lam viec
    env['PYTHONIOENCODING'] = 'utf-8'
    env['PYTHONDONTWRITEBYTECODE'] = '1'

    fin = None
    job = None
    p = None
    out_cap = err_cap = None
    killed = None                                              # None | 'tle' | 'ole'
    mem_bytes = int(mem_mb) * 1024 * 1024 if mem_mb and mem_mb > 0 else 0

    def kill_all():
        try:
            if IS_WIN:
                if job is not None:
                    job.terminate()
                p.kill()
            else:
                import signal
                try:
                    os.killpg(p.pid, signal.SIGKILL)
                except (OSError, ProcessLookupError):
                    p.kill()
        except Exception:
            pass

    try:
        fin = open(stdin_path, 'rb') if stdin_path else None
        try:
            if IS_WIN:
                job = WinJob(mem_bytes, int(procs))
                p = subprocess.Popen(cmd, cwd=cwd, stdin=fin if fin else subprocess.DEVNULL,
                                     stdout=subprocess.PIPE, stderr=subprocess.PIPE, env=env,
                                     creationflags=CREATE_SUSPENDED | CREATE_NO_WINDOW, bufsize=0)
                try:
                    job.assign(int(p._handle))                 # gan vao job KHI CON TAM DUNG, roi moi cho chay
                except OSError:
                    p.kill()
                    raise
                ntdll.NtResumeProcess(wintypes.HANDLE(int(p._handle)))
            else:
                import resource

                def set_limits():
                    if mem_bytes > 0:
                        resource.setrlimit(resource.RLIMIT_AS, (mem_bytes, mem_bytes))
                    cpu = int(time_s) + 2
                    resource.setrlimit(resource.RLIMIT_CPU, (cpu, cpu))
                    resource.setrlimit(resource.RLIMIT_FSIZE, (64 * 1024 * 1024, 64 * 1024 * 1024))
                    resource.setrlimit(resource.RLIMIT_CORE, (0, 0))
                    if 0 < int(procs) <= 1:        # nproc dem theo tai khoan nen chi dat duoc dang "khong cho tao them"
                        resource.setrlimit(resource.RLIMIT_NPROC, (1, 1))

                p = subprocess.Popen(cmd, cwd=cwd, stdin=fin if fin else subprocess.DEVNULL,
                                     stdout=subprocess.PIPE, stderr=subprocess.PIPE, env=env,
                                     preexec_fn=set_limits, start_new_session=True, bufsize=0)
        except (OSError, ValueError) as e:
            res.update(ok=False, status='error', exit_code=-1,
                       message='Khong khoi chay duoc chuong trinh: %s' % e)
            return res, b'', b''

        t0 = time.monotonic()
        out_cap = Capture(p.stdout, int(out_limit))
        err_cap = Capture(p.stderr, int(err_limit))
        out_cap.start()
        err_cap.start()

        while True:
            if p.poll() is not None:
                break
            if out_cap.over:
                killed = 'ole'
                kill_all()
                break
            if time.monotonic() - t0 >= float(time_s):
                killed = 'tle'
                kill_all()
                break
            time.sleep(0.005)

        try:
            p.wait(timeout=5)
        except subprocess.TimeoutExpired:
            kill_all()
        res['time_ms'] = int((time.monotonic() - t0) * 1000)
        res['exit_code'] = p.returncode

        # Chuong trinh da ket thuc (hoac bi diet): don toan bo cay tien trinh con sot lai roi cho luong doc ket thuc
        if IS_WIN and job is not None:
            peak, cpu_ms = job.stats()
            res['peak_kb'] = peak // 1024
            res['cpu_ms'] = cpu_ms
            job.terminate()
        else:
            try:
                import signal
                os.killpg(p.pid, signal.SIGKILL)
            except Exception:
                pass
            try:
                import resource
                ru = resource.getrusage(resource.RUSAGE_CHILDREN)
                res['peak_kb'] = int(ru.ru_maxrss)
                res['cpu_ms'] = int((ru.ru_utime + ru.ru_stime) * 1000)
            except Exception:
                pass
        out_cap.join(3)
        err_cap.join(3)

        out = bytes(out_cap.buf)
        err = bytes(err_cap.buf)
        res['out_truncated'] = out_cap.over

        # ---- Phan loai ket qua ----
        rc = p.returncode
        if killed == 'tle':
            res['status'] = 'tle'
        elif killed == 'ole':
            res['status'] = 'ole'
        elif rc != 0:
            res['status'] = 're'
            hit_limit = mem_bytes > 0 and res['peak_kb'] * 1024 >= 0.9 * mem_bytes
            says_memory = (b'MemoryError' in err) or (b'bad_alloc' in err) or (b'out of memory' in err.lower())
            if hit_limit or says_memory or (IS_WIN and rc is not None and (rc & 0xFFFFFFFF) in WIN_MEMORY_EXIT_CODES):
                res['status'] = 'mle'
        return res, out, err
    finally:
        if p is not None and p.poll() is None:
            kill_all()
        if fin:
            fin.close()
        for pipe in (getattr(p, 'stdout', None), getattr(p, 'stderr', None)):
            try:
                if pipe:
                    pipe.close()
            except Exception:
                pass
        if job is not None:
            job.close()


# =========================================================
# TU KIEM TRA (python sandbox_run.py --selftest)
# =========================================================
def selftest():
    import tempfile
    py = sys.executable
    wd = tempfile.mkdtemp(prefix='sandbox_test_')
    cases = [
        ('Chay binh thuong (in 2)',        [py, '-c', 'print(1+1)'],                                   dict(t=5, m=256, p=1), 'ok'),
        ('Vong lap vo han -> het gio',      [py, '-c', 'while True: pass'],                             dict(t=1, m=256, p=1), 'tle'),
        ('Xin 400MB khi gioi han 128MB',    [py, '-c', 'x = bytearray(400*1024*1024); print(len(x))'],  dict(t=10, m=128, p=1), 'mle'),
        ('Loi chay (chia cho 0)',           [py, '-c', 'print(1/0)'],                                   dict(t=5, m=256, p=1), 're'),
        ('Tao tien trinh con khi procs=1',  [py, '-c', 'import subprocess,sys; subprocess.run([sys.executable,"-c","print(7)"],check=True)'],
                                                                                                       dict(t=10, m=256, p=1), 're'),
        ('In vo han -> vuot output',        [py, '-c', 'import sys\nwhile True: sys.stdout.write("x"*5000)'], dict(t=10, m=256, p=1, o=100000), 'ole'),
    ]
    sai = 0
    print('Nen tang: %s | Python: %s' % ('Windows (Job Object)' if IS_WIN else 'Linux (setrlimit)', sys.version.split()[0]))
    for ten, cmd, o, mong_doi in cases:
        r, out, err = run_once(cmd, wd, o['t'], o['m'], o['p'], o.get('o', 1048576), 65536)
        dung = r['status'] == mong_doi
        sai += 0 if dung else 1
        print('[%s] %-34s -> %-4s (mong doi %-3s) %5d ms, dinh %6d KB' % (
            'DUNG' if dung else 'SAI ', ten, r['status'], mong_doi, r['time_ms'], r['peak_kb']))
        if not dung and (err or r['message']):
            print('       chi tiet:', (r['message'] or err.decode('utf-8', 'replace'))[:200].replace('\n', ' | '))
    print('Tat ca dung.' if sai == 0 else 'Co %d truong hop sai: xem huong dan cai dat / thu tang --procs.' % sai)
    return 0 if sai == 0 else 1


# =========================================================
# DONG LENH
# =========================================================
def main(argv):
    ap = argparse.ArgumentParser(add_help=False)
    ap.add_argument('--cwd', default='.')
    ap.add_argument('--time', type=float, default=5.0)
    ap.add_argument('--memory', type=int, default=256)
    ap.add_argument('--procs', type=int, default=1)
    ap.add_argument('--stdin', default=None)
    ap.add_argument('--stdout', default=None)
    ap.add_argument('--stderr', default=None)
    ap.add_argument('--out-limit', type=int, default=1048576)
    ap.add_argument('--err-limit', type=int, default=65536)
    ap.add_argument('--selftest', action='store_true')
    ap.add_argument('cmd', nargs=argparse.REMAINDER)
    a = ap.parse_args(argv)

    if a.selftest:
        return selftest()

    cmd = a.cmd[1:] if a.cmd and a.cmd[0] == '--' else a.cmd
    if not cmd:
        print(json.dumps({'ok': False, 'status': 'error', 'exit_code': -1, 'message': 'Thieu LENH can chay'}))
        return 2

    res, out, err = run_once(cmd, a.cwd, a.time, a.memory, a.procs, a.out_limit, a.err_limit, a.stdin)

    for path, data in ((a.stdout, out), (a.stderr, err)):
        if path:
            try:
                with open(path, 'wb') as f:
                    f.write(data)
            except OSError as e:
                res.update(ok=False, status='error', message='Khong ghi duoc file ket qua: %s' % e)
    sys.stdout.write(json.dumps(res) + '\n')
    sys.stdout.flush()
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))