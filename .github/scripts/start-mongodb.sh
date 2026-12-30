#!/usr/bin/env bash
# Starts a replica set with one member on port 27017. The argument is the version of MongoDB.
set -eu

shell='$(command -v mongosh || command -v mongo) --quiet --eval'
docker run -d --name replica -p 27017:27017 "mongo:$1" --replSet rs0 --bind_ip_all

for _ in $(seq 1 60); do
    docker exec replica sh -c "$shell 'db.runCommand({ ping: 1 }).ok'" && break
    sleep 1
done
docker exec replica sh -c "$shell 'rs.initiate({ _id: \"rs0\", members: [{ _id: 0, host: \"127.0.0.1:27017\" }] })'"

for _ in $(seq 1 60); do
    [ "$(docker exec replica sh -c "$shell 'db.hello().isWritablePrimary'")" = true ] && exit 0
    sleep 1
done
echo "::error::The replica set has no primary"
exit 1
