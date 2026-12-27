#include <errno.h>
#include <seccomp.h>
#include <stdio.h>
#include <unistd.h>

int main(int argc, char **argv)
{
    if (argc < 2) {
        return 64;
    }
    scmp_filter_ctx filter = seccomp_init(SCMP_ACT_ALLOW);
    if (!filter) {
        return 70;
    }

    // The analyzer communicates over existing pipes. It needs no sockets.
    int syscalls[] = {
        SCMP_SYS(socket), SCMP_SYS(socketpair), SCMP_SYS(connect), SCMP_SYS(io_uring_setup)
    };
    for (size_t i = 0; i < sizeof(syscalls) / sizeof(syscalls[0]); i++) {
        if (seccomp_rule_add(filter, SCMP_ACT_ERRNO(EPERM), syscalls[i], 0) < 0) {
            seccomp_release(filter);
            return 70;
        }
    }
    if (seccomp_load(filter) < 0) {
        seccomp_release(filter);
        return 70;
    }
    seccomp_release(filter);
    execv(argv[1], argv + 1);
    perror("execv");
    return 70;
}
