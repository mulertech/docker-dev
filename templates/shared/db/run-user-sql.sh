#!/usr/bin/env bash
# Loads the functions of the entrypoint instead of relying on being sourced by it: that depends on
# the executable bit, which Docker Desktop reports as set on every mounted file.
source /usr/local/bin/docker-entrypoint.sh
docker_setup_env mysqld # The argument is read by the MySQL image, and ignored by the PostgreSQL ones
docker_process_init_files /mtdocker-sql/*
