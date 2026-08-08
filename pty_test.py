import os
import pty

pid, fd = pty.fork()

if pid == 0:
    os.execvp("/bin/bash", ["/bin/bash"])

while True:
    data = os.read(fd, 4096)
    if not data:
        break
    os.write(1, data)
