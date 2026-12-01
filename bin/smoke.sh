#!/bin/bash
# End-to-end smoke test against the running HTTP API.
set -euo pipefail
BASE=http://127.0.0.1:8099
MID="smoke-$$"

j() { python3 -I -m json.tool; }

echo "== create match =="
curl -s -X POST "$BASE/matches" -H 'Content-Type: application/json' -d "{
  \"match_id\": \"$MID\",
  \"team_a\": {\"players\": [1,2,3,4,5,6,7,8,9,10,11,12], \"liberos\": [11,12]},
  \"team_b\": {\"players\": [1,2,3,4,5,6,7,8,9,10,11,12], \"liberos\": [11,12]}
}" | j

LU_A=$(python3 -I -c "import json;print(json.dumps({'team':'A','players_by_position':{1:1,2:2,3:3,4:4,5:5,6:6}}))")
LU_B=$(python3 -I -c "import json;print(json.dumps({'team':'B','players_by_position':{1:1,2:2,3:3,4:4,5:5,6:6}}))")
echo "== lineups =="
curl -s -X POST "$BASE/matches/$MID/lineups" -H 'Content-Type: application/json' -d "$LU_A" | j
curl -s -X POST "$BASE/matches/$MID/lineups" -H 'Content-Type: application/json' -d "$LU_B" | j

echo "== start set =="
curl -s -X POST "$BASE/matches/$MID/sets/start" -H 'Content-Type: application/json' -d '{"first_server":"A"}' | j

echo "== A1 serves, A wins the rally =="
curl -s -X POST "$BASE/matches/$MID/service-hits" -H 'Content-Type: application/json' -d '{"team":"A","player":1}' | j
curl -s -X POST "$BASE/matches/$MID/points" -H 'Content-Type: application/json' -d '{"winner":"A"}' | j

echo "== Libero #11 replaces P5 starter #5 =="
curl -s -X POST "$BASE/matches/$MID/libero-replacements" -H 'Content-Type: application/json' -d '{"team":"A","entering":11,"leaving":5}' | j

echo "== second Libero replacement without a completed rally -> 422 =="
curl -s -w "\nHTTP %{http_code}\n" -X POST "$BASE/matches/$MID/libero-replacements" -H 'Content-Type: application/json' -d '{"team":"A","entering":5,"leaving":11}'

echo "== wrong server #9 flagged but recorded =="
curl -s -X POST "$BASE/matches/$MID/service-hits" -H 'Content-Type: application/json' -d '{"team":"A","player":9}' | j
curl -s -X POST "$BASE/matches/$MID/points" -H 'Content-Type: application/json' -d '{"winner":"A"}' | j

echo "== sanction rotation fault =="
curl -s -X POST "$BASE/matches/$MID/rotation-faults" -H 'Content-Type: application/json' -d '{"team":"A"}' | j

echo "== final snapshot =="
curl -s "$BASE/matches/$MID" | j
echo "SMOKE OK"
