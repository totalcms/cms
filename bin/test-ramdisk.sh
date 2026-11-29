#!/usr/bin/env bash
#
# A RAM disk for the parallel test workers' sandboxes (macOS).
#
#   bin/test-ramdisk.sh          mount it (composer run test:ramdisk)
#   bin/test-ramdisk.sh eject    eject it (composer run test:ramdisk:eject)
#   bin/test-ramdisk.sh status   say whether it is mounted
#
# The suite writes and deletes thousands of small files per run, and about a
# third of its CPU time went to the kernel doing that on disk. On a RAM disk
# the parallel suite ran in 81s against 95-97s (2026-11-29). While the disk
# is mounted, tests/worker-paths.php puts the sandboxes on it; ejected, they
# go back to the system temp folder. Nothing else changes.
#
# The disk is gone after a restart. bin/runtests.sh mounts it when it is
# missing (TCMS_RAMDISK=0 stops that), so the first run after a restart does.
# It takes memory only as files are written; the sandboxes need about 75 MB.

set -euo pipefail

NAME="tcms-tests"
VOLUME="/Volumes/$NAME"
SIZE_MB="${TCMS_RAMDISK_MB:-1024}"

if [ "$(uname)" != "Darwin" ]; then
	echo "The test RAM disk is for macOS only." >&2
	exit 1
fi

mounted() { mount | grep -q " on $VOLUME "; }

case "${1:-mount}" in
	mount)
		if mounted; then
			echo "Already mounted at $VOLUME"
			exit 0
		fi

		sectors=$((SIZE_MB * 2048))
		# `diskutil image` is the newer command; older macOS has only hdiutil.
		if diskutil image attach --help >/dev/null 2>&1; then
			device=$(diskutil image attach --noMount "ram://$sectors" | awk 'NR==1 {print $1}')
		else
			device=$(hdiutil attach -nomount "ram://$sectors" | awk 'NR==1 {print $1}')
		fi
		diskutil erasevolume HFS+ "$NAME" "$device" >/dev/null

		# Keep Spotlight and the file-event log out of it: both react to every
		# file a test writes, which is the work the disk is there to save.
		touch "$VOLUME/.metadata_never_index"
		mkdir -p "$VOLUME/.fseventsd" && touch "$VOLUME/.fseventsd/no_log"

		echo "Mounted ${SIZE_MB} MB at $VOLUME ($device). Test sandboxes go there until it is ejected."
		;;
	eject)
		if ! mounted; then
			echo "Not mounted."
			exit 0
		fi
		diskutil eject "$VOLUME" >/dev/null
		echo "Ejected $VOLUME. Test sandboxes are back in the system temp folder."
		;;
	status)
		if mounted; then
			df -h "$VOLUME" | awk 'NR==2 {print "Mounted at '"$VOLUME"': " $3 " used of " $2}'
		else
			echo "Not mounted."
		fi
		;;
	*)
		echo "Usage: bin/test-ramdisk.sh [mount|eject|status]" >&2
		exit 1
		;;
esac
