#define _GNU_SOURCE

#include <errno.h>
#include <fcntl.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/stat.h>
#include <unistd.h>

/*
 * Read one regular file below a root directory without following symlinks.
 * Every path component is opened relative to its parent descriptor, so renaming
 * a path after it was checked cannot redirect the read to another file.
 */
int main(int argc, char **argv)
{
    int current = -1;
    const char *part;
    struct stat info;
    char buffer[16384];

    if (argc != 3 || argv[2][0] == '\0' || argv[2][0] == '/') {
        return 2;
    }

    current = open(argv[1], O_RDONLY | O_DIRECTORY | O_NOFOLLOW | O_CLOEXEC);
    if (current < 0) {
        goto fail;
    }

    part = argv[2];
    while (*part != '\0') {
        const char *slash = strchr(part, '/');
        size_t length = slash == NULL ? strlen(part) : (size_t) (slash - part);
        char *segment;
        int next;
        int flags = O_RDONLY | O_NOFOLLOW | O_CLOEXEC;

        if (length == 0
            || (length == 1 && part[0] == '.')
            || (length == 2 && part[0] == '.' && part[1] == '.')) {
            goto fail;
        }
        if (slash != NULL) {
            flags |= O_DIRECTORY;
        }

        segment = strndup(part, length);
        if (segment == NULL) {
            goto fail;
        }
        next = openat(current, segment, flags);
        free(segment);
        if (next < 0) {
            goto fail;
        }
        close(current);
        current = next;

        if (slash == NULL) {
            break;
        }
        part = slash + 1;
    }

    if (fstat(current, &info) != 0 || !S_ISREG(info.st_mode) || info.st_nlink != 1) {
        goto fail;
    }

    for (;;) {
        ssize_t count = read(current, buffer, sizeof(buffer));
        ssize_t offset = 0;

        if (count < 0 && errno == EINTR) {
            continue;
        }
        if (count < 0) {
            goto fail;
        }
        if (count == 0) {
            break;
        }
        while (offset < count) {
            ssize_t written = write(STDOUT_FILENO, buffer + offset, (size_t) (count - offset));
            if (written < 0 && errno == EINTR) {
                continue;
            }
            if (written <= 0) {
                goto fail;
            }
            offset += written;
        }
    }

    if (close(current) != 0) {
        current = -1;
        goto fail;
    }
    return 0;

fail:
    if (current >= 0) {
        close(current);
    }
    fprintf(stderr, "carstio-safe-read: unsafe or unreadable file\n");
    return 1;
}
