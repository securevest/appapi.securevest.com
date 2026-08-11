#!/bin/bash
set -e
cp Dockerfile Dockerfile.web.bak
cp Dockerfile.worker Dockerfile
eb deploy securevest-worker
cp Dockerfile.web.bak Dockerfile
rm Dockerfile.web.bak