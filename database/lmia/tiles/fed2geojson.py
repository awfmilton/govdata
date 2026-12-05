"""Elections Canada 2023 federal electoral districts (SHP) -> WGS84 GeoJSON, one feature per riding; updates names in ridings_2023.csv."""
import sys, csv, geopandas as gpd
g = gpd.read_file(sys.argv[1])
g['fed'] = g['ED_CF_NUM'].astype(str)
g = g.dissolve(by='fed', aggfunc='first').reset_index()          # a few ridings come as several rows
g['geometry'] = g.geometry.simplify(10)
g = g.to_crs(4326)
g['name'] = g['ED_NAMEE'].str.split(',').str[0]; g['name_fr'] = g['CF_NOMF'].str.split(',').str[0]   # some rows repeat the name: 'Halifax,Halifax'
g[['fed', 'name', 'name_fr', 'geometry']].to_file(sys.argv[2], driver='GeoJSON', COORDINATE_PRECISION=5)
names = dict(zip(g['fed'], g['name']))
rows = list(csv.reader(open(sys.argv[3], encoding='utf-8')))
for r in rows[1:]:
    r[2] = names[r[0]]
csv.writer(open(sys.argv[3], 'w', newline='', encoding='utf-8')).writerows(rows)
print(len(g), file=sys.stderr)
