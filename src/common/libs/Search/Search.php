<?php

require_once __DIR__ . '/BaseSearch.php';
require_once __DIR__ . '/SearchCMS.php';
require_once __DIR__ . '/SearchProjects.php';
require_once __DIR__ . '/SearchClients.php';
require_once __DIR__ . '/SearchLocations.php';
require_once __DIR__ . '/SearchUsers.php';
require_once __DIR__ . '/SearchVendors.php';
require_once __DIR__ . '/../Documents/documentSearch.php';

class Search extends BaseSearch
{

    protected array $providers;

    public function __construct(?int $instance_id = null)
    {
        parent::__construct($instance_id);

        $this->providers=[
            new SearchCMS($instance_id),
            new SearchProjects($instance_id),
            new SearchClients($instance_id),
            new SearchLocations($instance_id),
            new SearchUsers($instance_id),
            new SearchVendors($instance_id)
        ];
    }

    /**
     * Run load on each of the providers
     *
     * @return array An array of search objects
     */
    public function load(): array
    {

        $output = [];
        foreach ($this->providers as $provider){
            $output = array_merge($output, $provider->load());
        }
        return $output;
    }

    /**
     * The numbered documents that match, which the database searches rather than loading them all as search() does. Those
     * with the number that was searched for come first, and only documents that the user may see are found.
     *
     * @return array ["results" => as documentSearchRows() has them, "total" => how many match, "exact" => how many have the number]
     */
    public function documents(string $term, int $limit=5): array
    {
        $term = trim($term);
        if ($term === "") return ["results" => [], "total" => 0, "exact" => 0];
        $found = documentSearch(documentSearchFilters(["q" => $term]), "date", true, $limit);
        return ["results" => documentSearchRows($found['rows']), "total" => $found['total'], "exact" => $found['exact']];
    }
}
